# CRM service API for CompanyOS

Read-only endpoints that let the CompanyOS hub read CRM data and pick up new events.
Nothing here can create, change or delete CRM data.

## Setup

1. Generate a key and put it in `.env` (never commit it):

   ```
   php -r "echo bin2hex(random_bytes(32));"
   COMPANYOS_SERVICE_KEY=<the key>
   ```

   Use the same key in CompanyOS. If the server uses `php artisan config:cache`, run it again after changing `.env`.

2. Run the migration (creates `outbox_events`):

   ```
   php artisan migrate --path=database/migrations/2026_11_27_100000_create_outbox_events_table.php
   ```

   Until the table exists, events are not recorded (the error is logged); sales, leads and payments still save normally.

## Authentication

Send the key on every request:

```
X-Service-Key: <key>
```

`Authorization: Bearer <key>` also works. Missing or wrong key → `401`. Key not set on the server → `503`.
Rate limit: 120 requests per minute.

## Conventions

- Base URL: `{CRM_URL}/api/v1/service`
- Success: `{ "data": ..., "meta": {...} }`
- Error: `{ "error": { "code": "VALIDATION_FAILED", "message": "...", "details": {...} } }`
- Dates: `YYYY-MM-DD`. `from`/`to` default to the current calendar month.
- Lists: `page` (default 1), `per_page` (default 25, max 100).
- Currencies: sales, invoices and PPC in **USD**; office expenses in **PKR**.

## Endpoints

| Method | Path | Query | Returns |
|---|---|---|---|
| GET | `/summary` | `from`, `to` (max 366 days) | Company figures for the range (below) |
| GET | `/sales` | `from`, `to`, `approval_status`, `status`, `team_id`, paging | Submitted sales (drafts excluded) by `sale_date` |
| GET | `/leads` | `status`, `source`, `from`/`to` (created), `follow_up_due=1`, `assigned_to` (user id), `open=1` (not customer/lost), paging | Leads (with brand, channel, campaign, AI score, follow-up and last contact dates) |
| GET | `/leads/stats` | `from`, `to` (required, max 93 days), `tz` (default `Asia/Karachi`), `brand_id`, `channel` (`unknown` = not recorded) | New leads by channel, brand (with channel split), day (in `tz`), status; top campaigns; not-contacted count; follow-ups due; 10 most recent |
| GET | `/invoices` | `status=unpaid` (default) \| `overdue` \| `all`, paging | Invoices with `amount_paid`, `amount_due` |
| GET | `/expenses` | `from`, `to`, `category`, paging | Office expenses (PKR) |
| GET | `/users` | paging | CRM users: name, email, role, team, account status |
| GET | `/events` | `after` (last id seen, default 0), `limit` (default 100, max 500) | New events in id order |
| GET | `/sales-team` | `tz` (default `Asia/Karachi`), `days` (7–365, default 90) | Active Agents and Managers: team ids (with sub/parent team), brand ids of those teams, `load` (open leads, hot open, new today, overdue follow-ups) and `performance` over `days` (leads assigned/won, approved non-refunded sales count/amount/biggest). Open = not customer/lost |

| GET | `/lead-activities` | `after` (last id seen; `latest` = only return the newest id), `limit` (max 200) | Lead timeline notes written by people (not system notes, not notes a suggestion added), oldest first, with lead status and author. `meta.next_after`, `meta.has_more` |
| GET | `/suggestions/outbox` | — | "After the call" emails a salesperson asked to send (`email_state=requested`): lead, subject, body, sender |

Action endpoint (action key) for lead assignment:

| Method | Path | Body | Does |
|---|---|---|---|
| POST | `/actions/leads/{id}/assign` | `user_id`, `reason?`, `only_if_unassigned?` (default true), `actor_email?` | Sets `assigned_to` and adds a timeline note with the reason. Same person again → `duplicate: true`. Owned by someone else and `only_if_unassigned` → 409 `ALREADY_ASSIGNED`. Inactive user → 422 `USER_NOT_AVAILABLE` |

Action endpoints (action key) for "After the call":

| Method | Path | Body | Does |
|---|---|---|---|
| POST | `/actions/leads/{id}/suggestions` | `source_activity_id`, `for_user_id?`, `note`, `follow_up_at?` (Y-m-d), `status?` (contacted\|follow_up\|proposal\|lost), `email_subject?`, `email_body?`, `can_email?`, `why?` | Stores a suggestion shown on the lead page. One per source note (`duplicate: true`); a newer one replaces a pending older one. Changes nothing on the lead |
| POST | `/actions/suggestions/{id}/email-result` | `sent` (bool), `error?` | Marks the requested email sent (adds a timeline note, sets last contact) or failed (shown on the lead page with "Try sending again"). 409 if no email was requested |

On the lead page (`admin.leads.ai-suggestions.decide`) the salesperson can edit the suggestion and press **Apply** (adds the note as a contact, sets follow-up and status), **Apply & send email** (also asks CompanyOS to send it from the brand inbox), or **Dismiss**. Table: `lead_ai_suggestions` (migration `2026_12_08_100000`); the lead page works without it until the migration runs.

### `/summary` definitions

These match the CRM finance dashboard, so both show the same numbers.

| Field | Meaning |
|---|---|
| `sales.booked`, `sales.count` | Approved sales with `sale_date` in range, gross (refunded and chargeback sales included; see `refunds_*`, `chargebacks_*`) |
| `sales.completed_revenue` | Approved completed sales plus refunded/chargeback sales at their net amount (amount − refunded − chargeback, never below 0), in range (CRM overview "revenue") |
| `sales.received` | Sale-linked receipts by `issued_at` + invoice payments by `paid_at`, void invoices excluded |
| `sales.refunds_total`, `refunds_count` | Sales refunded (`refunded_at`) in range |
| `sales.awaiting_approval_count` | Submitted sales still pending approval (any date) |
| `ppc.spend` | Team PPC spend for every month the range touches |
| `ppc.net_cash` | `received − ppc.spend` (PKR expenses not included) |
| `receivables.*` | Money still owed right now: open sale balances, open standalone invoices, overdue invoices |
| `leads.new_*` | Leads created in range, by status and source |
| `leads.follow_ups_due_count` | Open leads whose follow-up date is today or past |
| `expenses.total` | Office expenses in range (PKR) |
| `by_team` | Booked and received per team |

## Events

Polling pattern: call `/events?after=0`, process `data`, store `meta.next_after`, and call again with that value.
When `meta.has_more` is `true`, call again straight away. Event `id`s are unique and never reused, so the
consumer can skip any id it has already handled.

```json
{
  "id": 42,
  "source": "crm",
  "type": "sale.approved",
  "aggregate_type": "sale",
  "aggregate_id": 1187,
  "context": "live",
  "payload": { "sale_id": 1187, "amount": 1500, "currency": "USD", "...": "..." },
  "occurred_at": "2026-11-27T10:15:00+00:00"
}
```

| Type | When |
|---|---|
| `sale.submitted` | A sale is created (not as draft), or a draft is submitted |
| `sale.approved` / `sale.rejected` | Approval status changes |
| `sale.refunded` | A sale is marked refunded |
| `lead.created` | A lead is created |
| `lead.status_changed` | A lead's status changes (`previous_status` in payload) |
| `invoice.payment_received` | A payment is recorded on an invoice |

`context` is `import` for rows created by the CSV sale/lead import, so automations can skip notifications for
historical data. Otherwise it is `live`.

**Limitation:** bulk updates written as `Model::query()->update([...])` don't fire model events and so record no
event. All current create, approve and refund paths save models one by one.

## Code map

| File | Purpose |
|---|---|
| `app/Http/Middleware/VerifyServiceKey.php` | Key check (`service.key` alias) |
| `app/Http/Controllers/Api/Service/ServiceDataController.php` | Read endpoints |
| `app/Http/Controllers/Api/Service/ServiceEventController.php` | Events endpoint |
| `app/Services/CompanyOs/ServiceSummary.php` | Summary figures |
| `app/Support/Outbox.php` | Records events; never breaks the calling request |
| `app/Observers/OutboxObserver.php` | Turns Sale / Lead / InvoicePayment changes into events |
| `database/migrations/2026_11_27_100000_create_outbox_events_table.php` | Events table |
| `tests/Feature/CompanyOsServiceApiTest.php` | Tests (`php artisan test --filter=CompanyOsServiceApiTest`) |
| `docs/companyos-service-api.postman_collection.json` | Postman collection |

## Trello (client work, read-only)

Uses each team's existing Trello connection. Nothing is created or changed in Trello; card
descriptions, comments and attachments are never returned. Answers are cached for a minute.

- `GET /trello/boards?team_id=` — open boards of each connected team (`team_id` optional).
- `GET /trello/boards/{boardId}?team_id=` — the board's lists and open cards: name, due, `due_complete`, labels, members, last activity, link.
- `GET /trello/search?q=&team_id=` — cards and boards matching `q` (2–100 characters).
