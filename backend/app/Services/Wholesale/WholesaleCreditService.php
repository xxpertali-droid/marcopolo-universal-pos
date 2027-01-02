<?php

namespace App\Services\Wholesale;

use App\Models\CreditReminder;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\Setting;
use App\Models\Supplier;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Mail;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Wholesale credit management: credit limits, payment terms, due dates,
 * aging and payment reminders.
 *
 * Balances are never overwritten here — every change goes through the
 * ledger models (Customer::charge / receivePayment / creditNote) which write
 * an auditable entry with balance_after.
 */
class WholesaleCreditService
{
    /**
     * Default due date for a credit sale based on the customer's payment terms.
     */
    public function dueDateFor(Customer $customer, ?Carbon $from = null): ?string
    {
        $days = (int) $customer->credit_due_days;

        return $days > 0 ? ($from ?? now())->copy()->addDays($days)->toDateString() : null;
    }

    /**
     * Gate a new credit sale: refuse when the customer is on credit hold or
     * would exceed their effective credit limit. An explicit override is the
     * caller's responsibility (it audits the override).
     */
    public function assertCanTakeCredit(Customer $customer, float $amount, bool $override = false): void
    {
        if ($amount <= 0) {
            return;
        }

        if ($customer->credit_hold && ! $override) {
            throw ValidationException::withMessages([
                'customer_id' => 'This customer is on credit hold. An admin override is required to continue.',
            ]);
        }

        $limit = $customer->effectiveCreditLimit();
        if ($limit !== null && ((float) $customer->balance + $amount) > $limit && ! $override) {
            throw ValidationException::withMessages([
                'customer_id' => 'This customer is over their credit limit ('.number_format($limit, 2).'). An admin override is required to continue.',
            ]);
        }
    }

    /**
     * Age a party's ledger into current / 1-30 / 31-60 / 61-90 / 90+ buckets.
     *
     * Charges are consumed oldest-first by total credits (payments, credit
     * notes); whatever remains is bucketed by how many days past its due date
     * (falling back to the entry date when no due date was recorded).
     *
     * @param  Collection<int, CustomerLedgerEntry|object>  $entries
     * @return array{total:float, current:float, days_1_30:float, days_31_60:float, days_61_90:float, days_90_plus:float}
     */
    public function ageEntries(Collection $entries, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? now())->copy()->startOfDay();

        $charges = $entries
            ->filter(fn ($e) => in_array($e->type, ['sale', 'purchase'], true))
            ->sortBy(fn ($e) => ($e->due_date ?? $e->created_at)?->timestamp ?? 0)
            ->values();

        $credits = (float) $entries
            ->filter(fn ($e) => in_array($e->type, ['payment', 'adjustment'], true))
            ->sum('amount');

        $buckets = [
            'total' => 0.0,
            'current' => 0.0,
            'days_1_30' => 0.0,
            'days_31_60' => 0.0,
            'days_61_90' => 0.0,
            'days_90_plus' => 0.0,
        ];

        foreach ($charges as $charge) {
            $amount = (float) $charge->amount;
            if ($credits > 0) {
                $applied = min($credits, $amount);
                $credits = round($credits - $applied, 2);
                $amount = round($amount - $applied, 2);
            }
            if ($amount <= 0) {
                continue;
            }

            $due = $charge->due_date ? Carbon::parse($charge->due_date)->startOfDay() : Carbon::parse($charge->created_at)->startOfDay();
            $daysOverdue = (int) $due->diffInDays($asOf, false); // positive when past due

            $key = match (true) {
                $daysOverdue <= 0 => 'current',
                $daysOverdue <= 30 => 'days_1_30',
                $daysOverdue <= 60 => 'days_31_60',
                $daysOverdue <= 90 => 'days_61_90',
                default => 'days_90_plus',
            };

            $buckets[$key] = round($buckets[$key] + $amount, 2);
            $buckets['total'] = round($buckets['total'] + $amount, 2);
        }

        return $buckets;
    }

    /**
     * Deliver a payment reminder: email the customer (when an email is on file)
     * and raise an in-app notification for admins. The reminder is marked sent
     * with the actual delivery channel; email failures fall back to in-app.
     *
     * @return array{reminder:CreditReminder, delivered_via:string}
     */
    public function sendReminder(CreditReminder $reminder, ?int $userId = null): array
    {
        $customer = $reminder->customer;
        $message = $reminder->message ?: 'Payment reminder: outstanding balance due.';
        if ($customer) {
            $message = "Dear {$customer->name}, your outstanding balance is ".number_format((float) $customer->balance, 2)
                .' (overdue '.number_format((float) $reminder->overdue_amount, 2).'). Please arrange payment.';
        }

        $deliveredVia = 'internal';

        if ($customer && $customer->email) {
            try {
                Mail::raw($message, function ($mail) use ($customer) {
                    $mail->to($customer->email)->subject('Payment reminder');
                });
                $deliveredVia = 'email';
            } catch (\Throwable $e) {
                $deliveredVia = 'internal';
            }
        }

        $notified = NotificationService::notifyAdmins(
            'payment',
            'Payment reminder: '.($customer?->name ?? 'Customer'),
            $message,
            ['reminder_id' => $reminder->id, 'customer_id' => $reminder->customer_id],
            'normal',
            null,
            'credit-reminder-'.$reminder->id
        );

        if ($deliveredVia !== 'email' && $notified > 0) {
            $deliveredVia = 'in_app';
        }

        $reminder->update([
            'message' => $message,
            'channel' => $deliveredVia === 'email' ? 'email' : $deliveredVia,
            'status' => 'sent',
            'sent_at' => now(),
            'user_id' => $userId ?? $reminder->user_id,
        ]);

        return ['reminder' => $reminder->fresh('customer:id,name,email'), 'delivered_via' => $deliveredVia];
    }

    /**
     * Customers with an outstanding balance (for AR / outstanding reports).
     */
    public function customerOutstanding(): Collection
    {
        return Customer::inActiveBusiness()
            ->where('balance', '>', 0)
            ->orderByDesc('balance')
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'balance' => round((float) $c->balance, 2),
                'credit_limit' => $c->effectiveCreditLimit(),
                'credit_due_days' => (int) $c->credit_due_days,
                'credit_hold' => (bool) $c->credit_hold,
                'is_over_credit_limit' => $c->isOverCreditLimit(),
                'is_distributor' => (bool) $c->is_distributor,
            ]);
    }

    /**
     * Suppliers with an outstanding payable (for AP reports).
     */
    public function supplierOutstanding(): Collection
    {
        return Supplier::inActiveBusiness()
            ->where('payable', '>', 0)
            ->orderByDesc('payable')
            ->get()
            ->map(fn (Supplier $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'phone' => $s->phone,
                'payable' => round((float) $s->payable, 2),
                'payment_terms_days' => (int) $s->payment_terms_days,
            ]);
    }

    /**
     * Build reminder rows for customers with overdue receivables.
     * Idempotent per customer + day: a second run returns existing rows.
     *
     * @return Collection<int, CreditReminder>
     */
    public function generateReminders(?int $userId = null): Collection
    {
        $today = now()->startOfDay();
        $customers = Customer::inActiveBusiness()->where('balance', '>', 0)->with('ledgerEntries')->get();
        $created = collect();

        foreach ($customers as $customer) {
            $aging = $this->ageEntries($customer->ledgerEntries, $today);
            $overdue = round($aging['days_1_30'] + $aging['days_31_60'] + $aging['days_61_90'] + $aging['days_90_plus'], 2);
            if ($overdue <= 0) {
                continue;
            }

            $existing = CreditReminder::where('customer_id', $customer->id)
                ->whereDate('created_at', $today->toDateString())
                ->first();

            if ($existing) {
                $created->push($existing);
                continue;
            }

            $dueEntry = $customer->ledgerEntries
                ->filter(fn ($e) => $e->type === 'sale' && $e->due_date)
                ->sortBy('due_date')
                ->first();

            $reminder = CreditReminder::create([
                'customer_id' => $customer->id,
                'amount_due' => round((float) $customer->balance, 2),
                'overdue_amount' => $overdue,
                'due_date' => $dueEntry?->due_date,
                'channel' => 'internal',
                'status' => 'pending',
                'message' => "Payment reminder: {$customer->name} has ".number_format($overdue, 2).' overdue.',
                'business_type' => Setting::activeBusinessType(),
                'user_id' => $userId,
            ]);
            $created->push($reminder);
        }

        return $created;
    }
}
