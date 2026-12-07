# MarcoPolo POS — Business Module Matrix

Per-vertical feature comparison. ✅ supported · 🟡 partial · ❌ not modelled. Grounded in
`App\Support\BusinessType::modules()` + the real model inventory.

| Module / Capability | Retail | Grocery | Wholesale | Restaurant | Bakery | Medical | Electronics | Garments | Hotel | Catering |
|---|---|---|---|---|---|---|---|---|---|---|
| Weighted / loose-item sale | ❌ | ✅ | ✅ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ |
| Units (kg/g/L/mL/piece/pack) | ✅ | ✅ | ✅ | 🟡 | ✅ | ✅ | ❌ | ❌ | ❌ | ✅ |
| Product variants (size/color) | ✅ | ✅ | 🟡 | 🟡 | 🟡 | ❌ | ✅ | ✅ | ❌ | 🟡 |
| Batch tracking | ✅ | ✅ | ✅ | 🟡 | ✅ | ✅ | ❌ | ❌ | ❌ | 🟡 |
| Serial / IMEI tracking | 🟡 | ❌ | ❌ | ❌ | ❌ | ❌ | ✅ | ❌ | ❌ | ❌ |
| Expiry tracking + block expired | ✅ | ✅ | ✅ | 🟡 | ✅ | ✅ | ❌ | ❌ | ❌ | 🟡 |
| Wholesale / bulk pricing | ✅ | ✅ | ✅ | ❌ | ✅ | 🟡 | 🟡 | ❌ | ❌ | ✅ |
| Minimum order qty | 🟡 | ✅ | ✅ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ |
| Recipe + ingredient inventory + costing | ❌ | ❌ | ❌ | ✅ | ✅ | ❌ | ❌ | ❌ | 🟡 | ✅ |
| KOT / KDS / kitchen stations | ❌ | ❌ | ❌ | ✅ | ✅ | ❌ | ❌ | ❌ | 🟡 | 🟡 |
| Tables / floors / split bills | ❌ | ❌ | ❌ | ✅ | ❌ | ❌ | ❌ | ❌ | ✅ | ❌ |
| Prescriptions | ❌ | ❌ | ❌ | ❌ | ❌ | ✅ | ❌ | ❌ | ❌ | ❌ |
| Rooms / reservations / folios | ❌ | ❌ | ❌ | 🟡 | ❌ | ❌ | 🟡 | ❌ | ✅ | ❌ |
| Events / packages / per-event P&L | ❌ | ❌ | ❌ | ❌ | 🟡 | ❌ | ❌ | ❌ | ❌ | ✅ |
| Loyalty points | ✅ | ✅ | 🟡 | 🟡 | ✅ | 🟡 | 🟡 | ✅ | ❌ | 🟡 |
| Credit limits + aging | ✅ | ✅ | ✅ | 🟡 | ✅ | ✅ | 🟡 | 🟡 | ✅ | ✅ |
| Gift vouchers / promotions / bundles | 🟡 | 🟡 | ❌ | ✅ | 🟡 | ❌ | 🟡 | 🟡 | ❌ | ❌ |
| Warranty + expiry alerts | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ✅ | ❌ | ❌ | ❌ |
| Repairs / service records | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ✅ | ❌ | 🟡 | ❌ |
| Installment sales | ❌ | ❌ | ✅ | ❌ | ❌ | ❌ | ✅ | ❌ | ❌ | ❌ |
| Size/color charts + seasonal pricing | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | 🟡 | ❌ | ❌ |
| Delivery challans / dispatch | ❌ | 🟡 | ✅ | ✅ | 🟡 | ❌ | 🟡 | ❌ | 🟡 | ✅ |
| Salesperson commissions | ❌ | 🟡 | ✅ | ❌ | ❌ | ❌ | 🟡 | 🟡 | ❌ | ❌ |
| Guest ID records + access control | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ✅ | ❌ |
| Housekeeping / maintenance | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ✅ | ❌ |
| Production planning + wastage | ❌ | ❌ | ❌ | 🟡 | ✅ | ❌ | ❌ | ❌ | ❌ | 🟡 |
| Batch-wise selling (pharmacy) | ❌ | ✅ | ❌ | ❌ | 🟡 | ✅ | ❌ | ❌ | ❌ | ❌ |
| Medicine alternatives | ❌ | ❌ | ❌ | ❌ | ❌ | ✅ | ❌ | ❌ | ❌ | ❌ |
| Custom cake orders + advance + delivery date | ❌ | ❌ | ❌ | ❌ | ✅ | ❌ | ❌ | ❌ | 🟡 | ❌ |
| Advance / installment payments | ✅ | ✅ | ✅ | 🟡 | ✅ | ✅ | ✅ | 🟡 | ✅ | ✅ |
| Per-business dashboard + nav | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |

**Isolation rule:** products/categories carry `business_type`; all vertical queries scope by the
active business type server-side. New vertical modules must follow the same pattern.
