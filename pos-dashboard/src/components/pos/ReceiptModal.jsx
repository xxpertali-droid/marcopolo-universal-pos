import { useState } from 'react'
import { Icon } from '../../icons.jsx'
import { payLabel } from '../ui.jsx'
import { formatWithSnapshot, useCurrency } from '../../utils/currency.js'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import ReceiptBarcode from './ReceiptBarcode.jsx'
import KitchenTicket from './KitchenTicket.jsx'
import { formatDateTime } from '../../utils/date.js'

// Thermal paper widths (58mm / 80mm) converted to CSS pixels (≈ 3.78 px/mm).
// 58mm → ~219px, 80mm → ~302px. These are the printable paper widths; the
// receipt content is laid out to fit without horizontal scroll.
const WIDTHS = { '58': 219, '80': 302 }

// KOT printing is a MODULE, not a business-type string: the backend endpoint is
// gated module:kot (restaurant-only). Gate the button on the active modules the
// backend actually reports, so a vertical without the kot/kitchen_display
// module (e.g. Catering) never sees a KOT button that would 403.

/**
 * Post-sale receipt with thermal-print support.
 *
 * Renders at a dynamic width (58mm or 80mm) taken from the business settings,
 * shows the business header (name / address / phone / logo), line items, tax &
 * discount detail, a barcode of the invoice number, and the configured footer.
 * For restaurant/catering businesses a separate Kitchen Order Ticket (KOT) can
 * be printed with one click.
 */
export default function ReceiptModal({
  open,
  order,
  cashierName,
  onClose,
  onNewOrder,
  settings: settingsProp,
  businessType: businessTypeProp,
}) {
  const { config } = useCurrency()
  const ctx = useBusiness() || {}
  const { t } = useLocale()
  const settings = settingsProp || ctx.settings || {}
  const businessType = businessTypeProp || ctx.businessType || ''

  const [kotOpen, setKotOpen] = useState(false)

  if (!open || !order) return null

  const width = WIDTHS[String(settings.receipt_width || '80')] || WIDTHS['80']
  const small = width === WIDTHS['58']
  const font = small ? 'text-[10px]' : 'text-[12px]'
  const title = small ? 'text-sm' : 'text-base'

  const d = order.created_at ? new Date(order.created_at) : new Date()
  const dateStr = formatDateTime(d, {
    month: 'short', day: 'numeric', year: 'numeric',
    hour: 'numeric', minute: '2-digit',
  })
  const items = order.items || []
  const credit = Number(order.credit_amount || 0)
  const discount = Number(order.discount_amount || 0)
  const loyaltyDiscount = Number(order.loyalty_discount || 0)
  const tax = Number(order.tax || 0)
  const subtotal = Number(order.subtotal || 0)
  const total = Number(order.total || 0)
  const paid = Number(order.paid_amount || 0)
  // Format every receipt amount in the currency that was on display at sale
  // time (the order's currency + exchange-rate snapshot), so a receipt printed
  // later never re-expresses a stored base amount through today's rate.
  const amt = (v) => formatWithSnapshot(v, order, config)

  const businessName = settings.business_name || 'Brew & Co.'
  const address = settings.business_address || ''
  const phone = settings.business_phone || ''
  const email = settings.business_email || ''
  const footer = settings.receipt_footer || 'Thank you for your purchase!'

  // A monogram acts as the brand mark when no logo image is configured.
  const monogram = (businessName || 'M').trim().charAt(0).toUpperCase()
  const logoUrl = settings.business_logo_url || settings.logo_url || null

  // KOT is a module-gated feature (module:kot on the backend). Show the button
  // only when the backend reports the kot or kitchen_display module active —
  // never based on a hardcoded business-type string (which leaked it into
  // Catering, where the endpoint 403s).
  const activeMods = settings.active_modules || {}
  const showKot = Boolean(activeMods.kot || activeMods.kitchen_display)

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4" data-print-mode={kotOpen ? 'kot' : 'receipt'}>
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />

      <div className="relative flex max-h-[calc(100vh-2rem)] w-full max-w-md flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
        {/* Receipt — only this element prints (see index.css @media print).
            Confined to the card height and scrollable so a long slip can be
            read on screen; the actions below always stay visible. */}
        <div className="flex flex-1 min-h-0 justify-center overflow-x-auto overflow-y-auto bg-slate-100 py-4">
          <div
            id="receipt-print"
            className="print-area bg-white px-2 py-4 text-slate-900 font-mono leading-relaxed"
            style={{ width }}
            data-width={String(settings.receipt_width || '80')}
          >
            {/* Business header / logo */}
            <div className="text-center border-b border-dashed border-slate-300 pb-3 mb-3">
              {logoUrl ? (
                <img src={logoUrl} alt="" className="mx-auto h-8 w-8 object-contain mb-1" />
              ) : (
                <div className="mx-auto mb-1 flex h-7 w-7 items-center justify-center rounded-full bg-navy font-sans text-white font-bold" style={{ fontSize: small ? 11 : 13 }}>
                  {monogram}
                </div>
              )}
              <p className={`${title} font-bold font-sans`}>{businessName}</p>
              {address && <p className="text-slate-500">{address}</p>}
              {phone && <p className="text-slate-500">Tel: {phone}</p>}
              {email && <p className="text-slate-500">{email}</p>}
              <p className={`${font} text-slate-500`}>{dateStr}</p>
            </div>

            {/* Order meta */}
            <div className={`${font} space-y-0.5 mb-2`}>
              <div className="flex justify-between"><span>{t('receipt.invoice')}</span><span className="font-bold">{order.order_number}</span></div>
              <div className="flex justify-between"><span>{t('receipt.cashier')}</span><span>{cashierName || '—'}</span></div>
              <div className="flex justify-between"><span>{t('receipt.customer')}</span><span>{order.customer?.name || order.customer || t('receipt.walkIn')}</span></div>
            </div>

            {/* Items */}
            <div className="border-t border-dashed border-slate-300 my-2" />
            <table className="w-full">
              <thead>
                <tr className={`${font} text-left text-slate-500`}>
                  <th>{t('receipt.item')}</th>
                  <th className="text-right">{t('receipt.qty')}</th>
                  <th className="text-right">{t('receipt.price')}</th>
                </tr>
              </thead>
              <tbody className={font}>
                {items.map((it) => (
                  <tr key={it.id}>
                    <td className="pr-1">
                      {it.product_name}
                      {it.variant_name && <span className="block text-slate-500">{it.variant_name}</span>}
                    </td>
                    <td className="text-right">{it.quantity}</td>
                    <td className="text-right">{amt(it.line_total)}</td>
                  </tr>
                ))}
              </tbody>
            </table>

            {/* Totals */}
            <div className="border-t border-dashed border-slate-300 my-2" />
            <div className={`${font} space-y-0.5`}>
              <div className="flex justify-between"><span>{t('receipt.subtotal')}</span><span>{amt(subtotal)}</span></div>
              {discount > 0 && (
                <div className="flex justify-between"><span>{t('receipt.discount')}</span><span>−{amt(discount)}</span></div>
              )}
              {loyaltyDiscount > 0 && (
                <div className="flex justify-between"><span>{t('receipt.loyalty')}</span><span>−{amt(loyaltyDiscount)}</span></div>
              )}
              <div className="flex justify-between"><span>{t('receipt.tax')}</span><span>{amt(tax)}</span></div>
              <div className={`flex justify-between font-bold ${small ? 'text-sm' : 'text-base'}`}><span>{t('receipt.total')}</span><span>{amt(total)}</span></div>
              <div className="flex justify-between mt-1"><span>{t('receipt.paid')} ({payLabel[order.payment_method] || order.payment_method})</span><span>{amt(paid)}</span></div>
              {credit > 0 && (
                <div className="flex justify-between text-crimson-600"><span>{t('receipt.credit')}</span><span>{amt(credit)}</span></div>
              )}
            </div>

            {/* Barcode */}
            <div className="mt-3 border-t border-dashed border-slate-300 pt-2">
              <ReceiptBarcode value={order.order_number} width={small ? 160 : 220} height={small ? 34 : 40} />
              <p className={`text-center ${font} text-slate-500 mt-0.5`}>{order.order_number}</p>
            </div>

            {/* Footer */}
            <div className="border-t border-dashed border-slate-300 mt-2 pt-2 text-center text-slate-500">
              <p className={font}>{footer}</p>
              <p className={`${font} mt-0.5`}>{t('receipt.poweredBy')}</p>
            </div>
          </div>
        </div>

        {/* Actions (not printed) */}
        <div className="flex flex-wrap gap-2 border-t border-slate-100 p-4">
          <button
            onClick={onClose}
            className="flex-1 rounded-xl bg-white py-3 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50"
          >
            {t('receipt.close')}
          </button>
          <button
            onClick={() => window.print()}
            className="flex flex-1 items-center justify-center gap-2 rounded-xl bg-navy py-3 text-sm font-semibold text-white hover:bg-navy-700"
          >
            <Icon name="print" className="h-4 w-4" /> {t('receipt.printReceipt')}
          </button>
          {showKot && (
            <button
              onClick={() => setKotOpen(true)}
              className="flex flex-1 items-center justify-center gap-2 rounded-xl bg-amber-500 py-3 text-sm font-semibold text-white hover:bg-amber-600"
            >
              <Icon name="clipboard" className="h-4 w-4" /> {t('receipt.printKot')}
            </button>
          )}
          <button
            onClick={onNewOrder}
            className="flex-1 rounded-xl bg-crimson py-3 text-sm font-semibold text-white hover:bg-crimson-600"
          >
            {t('receipt.newOrder')}
          </button>
        </div>
      </div>

      {showKot && (
        <KitchenTicket
          open={kotOpen}
          order={order}
          businessName={businessName}
          onClose={() => setKotOpen(false)}
          onPrint={() => window.print()}
        />
      )}
    </div>
  )
}
