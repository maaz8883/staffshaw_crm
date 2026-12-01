# Website lead intake (brand sites → CRM)

Brand websites send their form leads to the CRM server-to-server. The drop-in client is
`crm-connect/` in each brand site (see its README). This page is the CRM side.

## Setup per brand

```
php artisan migrate                      # once: brands.lead_key_hash, leads.channel/campaign/tracking
php artisan brand:lead-key --list        # brands and whether they have a key
php artisan brand:lead-key <brand id>    # prints CRM_LEAD_KEY=blk_... once; only its SHA-256 is stored
```

Running the command again replaces the key (the old one stops working). Put the key in the brand
site's `.env` as `CRM_LEAD_KEY`, with `CRM_LEAD_URL=https://crm.staffshaw.com/api/v1/intake/lead`.

## Endpoint

`POST /api/v1/intake/lead` — header `X-Brand-Key: <key>`, JSON body:

| Field | |
|---|---|
| `email` | required |
| `name`, `phone`, `company`, `service`, `budget`, `message`, `form` | optional |
| `fields` | other answers on the form (`{label: value}`), copied into the notes |
| `tracking` | `first_source/medium/campaign`, `last_*`, `gclid`, `msclkid`, `fbclid`, `utm_*`, `referrer`, `landing_page`, `page_url`, `ip`, `city`, `region`, `country`, `user_agent` |
| `honeypot` | anti-spam: if filled, answered 202 and discarded |

Responses: `201` new lead · `200` same email on this brand within 30 days (a note is added to that
lead instead) · `202` honeypot · `401` bad key · `422` invalid · `429` more than 10 per hour from one
visitor IP (and 60 per minute per brand).

## What the CRM does with it

- Brand from the key; team = the brand's first team (`brand_team`); status `new_lead`.
- Channel from the tracking (`App\Support\LeadChannel`): `ppc` (ad click id or paid medium), `smm`
  (social), `seo` (organic search), `email`, `referral`, `direct`, `other`; plus the campaign.
  `source` stays compatible with the existing UI (`social_media` for SMM, otherwise `website`).
- Notes: the message, then service, budget, form name and every other answer.
- The `lead.created` event (with channel and campaign) goes to CompanyOS, where the Sales agent drafts
  the first reply for approval.

Tests: `tests/Feature/LeadIntakeTest.php`, `tests/Unit/LeadChannelTest.php`.
