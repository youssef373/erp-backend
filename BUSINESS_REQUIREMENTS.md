# Mini ERP: Business Requirements

All the business requirements for the Mini ERP in one place. It combines three sources:

- **PRD**: [PRD — Mini ERP Business Logic](https://app.notion.com/p/0442cc5efdd8830d98ff01a57a010cfb) (Oct 31, 2026), the source of truth for business rules.
- **Backend board**: [Backend & Database Board](https://app.notion.com/p/4132cc5efdd881a19a07cb2d3eb9e49b), with 44 user stories derived from the PRD. "Story N" below refers to its Story ID.
- **Decisions made during delivery**: choices taken while building Phase 0 that the PRD left open. They are marked **[Decision]**.

Last compiled: 2026-12-23. If this file and the PRD disagree, the PRD wins. Update this file when it changes.

---

## 1. What the system is

A mini ERP for a **small wholesale distributor**. It manages inventory, purchasing and sales in one system and tracks every unit from the moment it is bought until it is sold and invoiced.

The company buys goods from suppliers, stores them in **more than one warehouse**, and sells them to **business customers**.

Two principles shape everything:

1. **Every operation is a formal document with a lifecycle** (purchase order, receipt, sales order, delivery, invoice and so on).
2. **Stock is never edited directly.** Stock levels are calculated from a ledger of movements.

### Definition of success

One full cycle runs **with no manual data fixes**, with correct stock at every step:

```
Purchase order → Goods receipt → Sales order → Delivery → Invoice → Payment
```

### Goals

- Every unit in stock can be traced to the document that brought it in or took it out.
- No sale can be confirmed for stock the company does not have.
- Large purchases need management approval before they are committed.
- Confirmed documents cannot be silently changed; corrections leave a trail.
- Managers see what needs their attention without having to look for it.

### Out of scope for version 1

- Accounting (chart of accounts, journal entries): a possible later phase
- HR and payroll
- Online payment collection: payments are recorded manually
- Multiple currencies and complex tax rules: **one fixed tax rate only**
- Multiple companies in one system
- Returns and credit notes: a candidate for version 2

---

## 2. Glossary

| Term | Meaning |
| --- | --- |
| SKU | Unique code that identifies one product |
| Stock movement | One entry in the stock ledger: a quantity in or out of one warehouse, with the document that caused it |
| On-hand quantity | Units physically in a warehouse: the sum of all its movements for that product |
| Reserved quantity | Units promised to confirmed sales orders but not yet delivered |
| Available quantity | On-hand minus reserved; **the only quantity that can be sold** |
| Reorder level | The available quantity below which the product should be bought again |
| Purchase order (PO) | A commitment to buy specific products from a supplier at agreed prices |
| Goods receipt | The record of goods actually arriving against a PO; it may cover part of the PO |
| Quotation | A price offer to a customer; it commits nothing and does not touch stock |
| Sales order (SO) | A confirmed customer order; it reserves stock |
| Delivery | The record of goods actually leaving the warehouse for a customer |
| Invoice | The bill for delivered goods |
| Reversing document | A new document that cancels the effect of an earlier one, instead of editing it |

---

## 3. Users and roles

There are five roles, and one user can hold more than one. A role limits both **what a user sees** and **what they can do**.

| Role | Can | Cannot |
| --- | --- | --- |
| **Admin** | Manage users, roles and settings; do anything any other role can | — |
| **Manager** | Approve or reject large POs; cancel confirmed documents; see all reports | Manage users |
| **Purchasing officer** | Manage suppliers; create and confirm POs | Approve their own POs; anything in sales |
| **Sales rep** | Manage customers; create quotations, sales orders and invoices; record payments | Sell below a product's minimum price; anything in purchasing |
| **Warehouse keeper** | Record receipts and deliveries; transfer stock; run stock counts | Create POs or sales orders |

Related stories: 6 (sign in/out), 7 (five roles, several per user), 8 (Admin manages users and roles), 9 (role-based access enforced on every endpoint).

---

## 4. Inventory

Inventory is the shared core. Purchasing adds to it, sales takes from it, and every change is a permanent ledger entry.

### 4.1 Products (Story 10)
- Each product has a unique **SKU**, name, category, unit of measure, default purchase price, sale price, **minimum sale price** and **reorder level**.
- A product that has any stock movement **cannot be deleted, only deactivated**.
- A deactivated product cannot be added to new documents but stays on old ones.

### 4.2 Warehouses (Story 11)
- The company has one or more warehouses; **exactly one is the default**.
- A warehouse holding stock cannot be deactivated.

### 4.3 Stock ledger (Stories 12, 13)
- Every change to stock is a **movement**: product, warehouse, signed quantity, movement type, source document, user and time.
- Movement types: **receipt, delivery, transfer out, transfer in, count adjustment**.
- Movements are **never edited or deleted**. A mistake is fixed by a new, opposite movement.
- On-hand, reserved and available quantities are shown per product per warehouse and in total.

### 4.4 Stock transfers (Story 14)
- Move a quantity of one or more products from one warehouse to another.
- Completing a transfer creates a transfer-out and a matching transfer-in movement, **together or not at all**.
- A transfer cannot move more than the **available** quantity in the source warehouse.

### 4.5 Stock counts (Stories 15, 16)
- A warehouse keeper enters the physically counted quantity for products in one warehouse.
- The system records an adjustment movement for the difference, with a **mandatory reason**: damaged, lost, found, or counting error.
- Adjustments **above a set value** need Manager approval (the threshold is a business setting; see section 10).

---

## 5. Purchasing

Purchasing commits the company to buy. **Stock rises only when goods actually arrive.**

### 5.1 Suppliers (Story 17)
- Name, contact details and payment terms (for example, 30 days).
- A supplier with open POs cannot be deactivated.

### 5.2 Purchase orders (Story 18)
- A PO has a supplier, a receiving warehouse, an expected date and one or more lines (product, quantity, unit price).
- Unit price defaults to the product's purchase price and can be changed on a draft.
- Line totals, tax and the PO total are **calculated by the system, never typed**.
- The same product cannot appear on two lines of one PO.

### 5.3 Approval (Story 19)
- A PO with a total **at or below** the approval limit is confirmed directly.
- A PO **above** the limit goes to **Pending approval**. A Manager approves it (it becomes Confirmed) or rejects it with a reason (it returns to Draft).
- **The person who created a PO can never approve it**, even if they are also a Manager.

### 5.4 Goods receipts (Story 20)
- A warehouse keeper records the quantity actually received per line.
- A receipt may cover part of a PO. The PO stays open until every line is fully received or a Manager closes the remainder.
- Receiving more than the ordered quantity is not allowed.
- Each receipt adds stock to the PO's warehouse at the moment it is recorded.
- The PO shows ordered, received and remaining quantity per line.

### 5.5 Cancel or close (Story 21)
- A PO can be cancelled only while nothing has been received against it.
- After a receipt, the open remainder can be closed, but what was received stays.

---

## 6. Sales

Sales **reserves** stock when an order is confirmed, **removes** it when goods leave, and **bills only what was delivered**.

### 6.1 Customers (Story 22)
- Name, contact details, payment terms and an optional **credit limit**.
- Outstanding balance = total of unpaid invoice amounts.

### 6.2 Quotations (Stories 23, 24, 25)
- Customer, validity date and lines (product, quantity, unit price).
- A quotation does **not** reserve or check stock.
- After its validity date it becomes **Expired** automatically.
- An accepted quotation converts to a sales order **in one step**, copying customer, lines and prices.

### 6.3 Sales orders (Stories 26, 27, 28, 29, 30)
- Customer, shipping warehouse and lines; created directly or from a quotation.
- Unit price defaults to the product's sale price. A sales rep **cannot go below the minimum sale price**.
- Confirming an SO **reserves the full ordered quantity of every line**. If any line exceeds the available quantity, the **whole confirmation is refused** and the short lines are shown.
- **One unit, one buyer:** when two users confirm orders for the same last units at the same moment, exactly one succeeds (Story 28).
- If the customer has a credit limit and outstanding balance plus this order exceeds it, confirmation needs **Manager approval**.
- Cancelling a confirmed SO with nothing delivered releases its reservations.

### 6.4 Deliveries (Story 31)
- A warehouse keeper records the quantity actually shipped per line.
- A delivery may cover part of an SO; delivering more than ordered is not allowed.
- Each delivery removes stock from the warehouse and **releases the same quantity of reservation**.

### 6.5 Invoices (Stories 32, 33)
- An invoice is created **from one delivery** and bills exactly what was delivered.
- Due date = invoice date + customer payment terms.
- An issued invoice is **never edited**. A wrong invoice is voided (only if unpaid) and a new one is issued.
- Each invoice can be printed or sent as a PDF.

### 6.6 Payments (Story 34)
- A sales rep records a payment against an invoice: amount, method (**cash, bank transfer, cheque**) and date.
- A payment cannot exceed the invoice's remaining balance.
- Invoice status follows payments: **Unpaid → Partially paid → Paid**.
- An unpaid invoice past its due date is shown as **Overdue**.

---

## 7. Document lifecycles

Every document moves through fixed states. **Only receipts and deliveries change on-hand stock** (plus transfers and count adjustments; see rule 5). Cancelling is allowed only before any receipt or delivery; after that, the open remainder is closed.

| Document | States, in order | Editable while |
| --- | --- | --- |
| Purchase order | Draft → Pending approval → Confirmed → Partially received → Received; or Cancelled, or Closed with remainder | Draft |
| Quotation | Draft → Sent → Accepted, Rejected or Expired | Draft, Sent |
| Sales order | Draft → Confirmed → Partially delivered → Delivered; or Cancelled, or Closed with remainder | Draft |
| Invoice | Unpaid → Partially paid → Paid; or Void (only while Unpaid); Overdue shown when past due | Never |
| Stock transfer | Draft → Done; or Cancelled | Draft |
| Stock count | Draft → Pending approval (if over threshold) → Done | Draft |

How each document affects stock:

| Event | On-hand | Reserved | Available |
| --- | --- | --- | --- |
| PO confirmed | — | — | — |
| Goods received | + qty | — | + qty |
| SO confirmed | — | + qty | − qty |
| SO cancelled (nothing delivered) | — | − qty | + qty |
| Delivery recorded | − qty | − qty | — |
| Transfer done | − source / + target | — | − source / + target |
| Count adjustment | ± difference | — | ± difference |

---

## 8. Business rules (system-wide)

These rules hold everywhere in the system, whoever acts and however the action is triggered (screen, API, background job).

1. **No negative stock.** Available quantity in any warehouse can never drop below zero.
2. **One unit, one buyer.** If two users confirm orders for the same last units at the same moment, exactly one succeeds and the other is refused with the current available quantity.
3. **Documents lock after Draft.** Once a document leaves Draft, its lines, quantities and prices cannot be edited. A correction is a cancellation (if allowed) or a reversing document.
4. **Cancel only before goods move.** A PO or SO can be cancelled only while nothing has been received or delivered against it. After that, the open remainder can be closed, but what moved stays.
5. **Stock moves only on physical events.** Receipts, deliveries, transfers and count adjustments change on-hand stock. Confirming an SO only reserves; confirming a PO changes nothing.
6. **Bill what was delivered.** An invoice never bills more than its delivery.
7. **No self-approval.** Nobody approves a document they created.
8. **Sequential numbering.** Each document type is numbered per year with no gaps or duplicates: `PO-2026-0001`, `SO-2026-0001`, `INV-2026-0001`. A cancelled document keeps its number.
9. **Prices are frozen on confirmation.** Changing a product's price later never changes confirmed documents.
10. **Everything is traceable.** Every state change records who did it, when, and the previous and new state. Every stock movement points to its source document.

---

## 9. Notifications, dashboard and reports

### 9.1 Notifications (Stories 35–39)
Users are notified **instantly, inside the app**, about anything that needs their action. Screens showing stock update **without a refresh**.

| Event | Who is notified |
| --- | --- |
| PO submitted for approval | All Managers |
| PO approved or rejected | The PO's creator |
| SO needs credit-limit approval | All Managers |
| Stock count adjustment needs approval | All Managers |
| Product drops below its reorder level | Managers and Purchasing officers |
| Goods received against a PO | The PO's creator |
| SO fully delivered | The SO's sales rep |
| Invoice becomes overdue | The invoice's sales rep and Managers |
| A document's status changes | Anyone currently viewing that document |

A notification links straight to the document and stays in the user's list until read.

### 9.2 Dashboard (Story 40)
The dashboard answers one question per role: **what needs my attention now?** It is filtered by role:

- Documents waiting for my approval
- Products below reorder level
- Open POs past their expected date
- SOs confirmed but not fully delivered
- Overdue invoices and total amount overdue
- Sales this month vs last month

### 9.3 Reports (Stories 41–44)

| Report | Answers |
| --- | --- |
| Stock on hand | How many units of each product sit in each warehouse, and their value at purchase price |
| Stock movement history | Every in and out for a product over a period, with source documents |
| Purchases by supplier | How much was ordered and received from each supplier over a period |
| Sales by customer / by product | Revenue and quantity per customer or product over a period |
| Receivables aging | Unpaid invoice amounts by customer, grouped by days overdue (0–30, 31–60, 61–90, 90+) |

Every list and report can be **filtered** by date range, warehouse and status, and **exported**.

---

## 10. Business settings

Values that admins can change without a code release (Story 1). Only Admins manage settings.

| Setting | Used by | Value |
| --- | --- | --- |
| PO approval limit | PO confirmation (5.3) | Open question: one value or per supplier? |
| Stock count adjustment threshold | Stock counts (4.5) | Open question: what value? |
| Tax rate | PO, SO and invoice totals | Open question: what rate, and does it apply to every product? |

> The BE-1 code in progress (not yet committed) assumes the approval limit is **per supplier**, the count threshold is **global**, and the tax rate is **per product**. This still has to be confirmed. Note that the PRD says "one fixed tax rate only", which argues for a single global tax rate.

---

## 11. Decisions made during delivery

Choices taken while building Phase 0 that refine the PRD.

- **[Decision] When a document gets its number** (Story 2): at the moment it **first leaves an editable state**. Drafts (and Sent quotations) have no number. Once a document is numbered it **cannot be deleted, only cancelled**, so the sequence never has gaps.
- **[Decision] The audit trail is append-only** (Story 3): entries cannot be edited or deleted, and database triggers enforce this. Background jobs acting for a user record that user as the actor; system actions record no user.
- **[Decision] Status changes only through the lifecycle engine** (Story 4): no screen, import or job may write a status directly.
- **[Decision] One API response shape** (Story 5): every versioned endpoint (`/api/v1/...`, and future versions) returns `{ data, error, meta }`, with stable error codes such as `auth.forbidden`.
- **[Decision] Access to the audit log and to settings is closed to everyone** until the roles stories (7–9) define who may see them.

---

## 12. Release phases and acceptance criteria

There are five phases, delivered in order. A phase starts only when every criterion of the phase before it passes. Phase 0 (Foundation) was added by the team and comes first.

### Phase 0: Foundation (technical)
- [ ] Story 1: Business settings store (approval limit, count threshold, tax rate). **In progress**
- [x] Story 2: Gapless sequential document numbering per type and year
- [x] Story 3: Audit trail for every document state change
- [x] Story 4: Document lifecycle engine and lock-after-Draft guard
- [x] Story 5: API conventions: versioning, error format, list filtering and pagination

### Phase 1: Users and roles (Stories 6–9)
- [ ] Users sign in and see only the screens their roles allow
- [ ] A Sales rep cannot open or act on any purchasing document

### Phase 2: Inventory (Stories 10–16)
- [ ] Products and warehouses can be created, edited and deactivated per the rules
- [ ] A stock count of 95 against an on-hand of 100 creates a −5 adjustment with a reason
- [ ] A transfer of 20 units moves them in one step, or not at all if only 15 are available

### Phase 3: Purchasing (Stories 17–21)
- [ ] A PO above the approval limit cannot be confirmed without a Manager
- [ ] The PO's creator cannot approve it, even if they are also a Manager
- [ ] Receiving 60 of 100 adds 60 to stock and leaves 40 open on the PO

### Phase 4: Sales (Stories 22–34)
- [ ] Confirming an SO for 10 units when 8 are available is refused and shows the short line
- [ ] Confirming an SO for 5 units reduces available by 5 and leaves on-hand unchanged
- [ ] Delivering 5 reduces on-hand by 5 and clears the reservation
- [ ] An invoice of 1,000 with a payment of 400 shows Partially paid, 600 remaining
- [ ] A confirmed SO cannot be edited

### Phase 5: Notifications and dashboard (Stories 35–44)
- [ ] Two users confirming orders for the same last unit at once: exactly one succeeds
- [ ] A Manager sees a new approval request without refreshing
- [ ] A product falling below its reorder level alerts purchasing immediately
- [ ] The dashboard shows each role only what concerns it

---

## 13. Story map (backend board)

Status as of 2026-12-23. Priority uses MoSCoW: Must, Should, Could.

| ID | Phase | Story | Priority | Status |
| --- | --- | --- | --- | --- |
| 1 | 0 Foundation | Business settings store (approval limit, count threshold, tax rate) | Must | Backlog (work started) |
| 2 | 0 Foundation | Gapless sequential document numbering per type and year | Must | Done |
| 3 | 0 Foundation | Audit trail for every document state change | Must | Done |
| 4 | 0 Foundation | Document lifecycle engine and lock-after-Draft guard | Must | Done |
| 5 | 0 Foundation | API conventions: versioning, error format, list filtering and pagination | Should | Done |
| 6 | 1 Users and roles | Sign in and sign out | Must | Backlog |
| 7 | 1 Users and roles | Five roles with permissions; a user can hold several | Must | Backlog |
| 8 | 1 Users and roles | Admin manages users and their roles | Must | Backlog |
| 9 | 1 Users and roles | Role-based access enforced on every endpoint | Must | Backlog |
| 10 | 2 Inventory | Product catalogue with SKU, prices and reorder level | Must | Backlog |
| 11 | 2 Inventory | Warehouses with exactly one default | Must | Backlog |
| 12 | 2 Inventory | Stock ledger: permanent movements, never edited | Must | Backlog |
| 13 | 2 Inventory | Stock levels: on-hand, reserved and available | Must | Backlog |
| 14 | 2 Inventory | Stock transfers between warehouses, all or nothing | Must | Backlog |
| 15 | 2 Inventory | Stock counts create adjustment movements with a reason | Must | Backlog |
| 16 | 2 Inventory | Manager approval for large stock count adjustments | Must | Backlog |
| 17 | 3 Purchasing | Suppliers with contact details and payment terms | Must | Backlog |
| 18 | 3 Purchasing | Draft purchase orders with system-calculated totals | Must | Backlog |
| 19 | 3 Purchasing | PO confirmation and Manager approval above the limit | Must | Backlog |
| 20 | 3 Purchasing | Goods receipts against a PO, partial allowed | Must | Backlog |
| 21 | 3 Purchasing | Cancel a PO or close its remainder | Must | Backlog |
| 22 | 4 Sales | Customers with payment terms, credit limit and outstanding balance | Must | Backlog |
| 23 | 4 Sales | Quotations: draft, send, accept or reject | Should | Backlog |
| 24 | 4 Sales | Quotations expire automatically after their validity date | Should | Backlog |
| 25 | 4 Sales | Convert an accepted quotation to a sales order in one step | Should | Backlog |
| 26 | 4 Sales | Draft sales orders with minimum price enforced | Must | Backlog |
| 27 | 4 Sales | Confirm a sales order: reserve stock, all lines or none | Must | Backlog |
| 28 | 4 Sales | One unit, one buyer: safe under simultaneous confirmations | Must | Backlog |
| 29 | 4 Sales | Manager approval when an order exceeds the customer's credit limit | Must | Backlog |
| 30 | 4 Sales | Cancel a sales order or close its remainder | Must | Backlog |
| 31 | 4 Sales | Deliveries against a sales order, partial allowed | Must | Backlog |
| 32 | 4 Sales | Invoices created from a delivery; never edited, void while unpaid | Must | Backlog |
| 33 | 4 Sales | Invoice as a PDF to print or send | Should | Backlog |
| 34 | 4 Sales | Record payments; invoice status follows | Must | Backlog |
| 35 | 5 Notifications | In-app notification list per user, kept until read | Must | Backlog |
| 36 | 5 Notifications | Notifications for approvals and document events | Must | Backlog |
| 37 | 5 Notifications | Reorder-level alert when a product runs low | Must | Backlog |
| 38 | 5 Notifications | Overdue invoice detection and alert | Should | Backlog |
| 39 | 5 Notifications | Real-time delivery: notifications, stock levels and document status | Must | Backlog |
| 40 | 5 Dashboard | Role-filtered dashboard data | Must | Backlog |
| 41 | 5 Dashboard | Stock reports: stock on hand with value, movement history | Should | Backlog |
| 42 | 5 Dashboard | Purchasing and sales reports | Should | Backlog |
| 43 | 5 Dashboard | Receivables aging report | Should | Backlog |
| 44 | 5 Dashboard | Export any list or report | Could | Backlog |

---

## 14. Open questions

These must be decided before the story that depends on them is Ready.

| # | Question | Blocks story |
| --- | --- | --- |
| 1 | What is the PO approval limit, and is it one value or per supplier? | 1, 19 |
| 2 | What is the value threshold for stock count adjustments that need approval? | 1, 16 |
| 3 | What is the fixed tax rate, and does it apply to every product? | 1, 18, 26 |
| 4 | Should an SO be able to ship from more than one warehouse? | 26 |
| 5 | Should one invoice cover several deliveries for the same customer? | 32 |
| 6 | Is exceeding a customer's credit limit a hard block or a Manager approval? (PRD assumes approval) | 29 |
| 7 | Are partial deliveries allowed for every customer, or can a customer require complete orders only? | 31 |
| 8 | Which timezone decides the year in a document number (for documents created around midnight on Dec 31)? | 2 (raised during delivery) |
