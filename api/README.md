# osTicket API Usage (v1.18.5.2)

## Authentication

All API requests require an `X-API-Key` header with a valid API key registered in the system.

## API Key Configuration

API keys must have the following permissions enabled:
- `can_create_tickets` — Create new tickets
- `can_read_tickets` — Read tickets and list non-closed tickets
- `can_update_tickets` — Update existing tickets, post replies, and post internal notes
- `can_exec_cron` — Execute cron tasks
- `can_read_faq` — Read and list KB FAQs and categories
- `can_manage_faq` — Create, update, and delete KB FAQs and categories

For ticket updates, replies, and internal notes, the API key **must be associated with a staff member** via the **Mapped Staff** dropdown in the admin panel (`Admin Panel → Manage → API Keys → Edit`).

KB write operations (create/update/delete) also require the key to be associated
with a staff member via **Mapped Staff**.

### IP Restriction

Each API key is bound to an IP address or CIDR range. The key will only accept requests from that source.

| Format | Example | Description |
|---|---|---|
| Single IP | `192.168.1.100` | Exact IP match |
| CIDR | `172.16.0.0/16` | Subnet range |
| Any | `0.0.0.0/0` | Accept all IPs |

### Admin GUI

When editing an API key in the admin panel:

1. **Can Read Tickets** checkbox — grants permission to call `read` and `list` endpoints
2. **Can Update Tickets** checkbox — grants permission to call `update`, `reply`, and `note` endpoints
3. **Can Read Knowledge Base** checkbox — grants permission to call KB `read` and `list` endpoints
4. **Can Manage Knowledge Base** checkbox — grants permission to call KB `create`, `update`, and `delete` endpoints
5. **Mapped Staff** dropdown — selects which staff member the API acts as (required for update/reply/note endpoints and all KB write endpoints)

Both checkboxes and the staff dropdown are available on the **Add** and **Edit** API Key forms.

### Migration for Existing Installations

Run the migration scripts in order to add the new columns to existing installations:

```sql
-- File: setup/scripts/migrate-api-update-v1.sql
ALTER TABLE `%TABLE_PREFIX%api_key`
  ADD COLUMN `can_update_tickets` TINYINT(1) UNSIGNED NOT NULL DEFAULT '1' AFTER `can_exec_cron`,
  ADD COLUMN `staff_id` int(10) unsigned NOT NULL DEFAULT '0' AFTER `can_update_tickets`;
```

```sql
-- File: setup/scripts/migrate-api-read-v2.sql
ALTER TABLE `%TABLE_PREFIX%api_key`
  ADD COLUMN `can_read_tickets` TINYINT(1) UNSIGNED NOT NULL DEFAULT '1' AFTER `can_update_tickets`;
```

For the KB API permissions, run the idempotent PHP migration from the project root:

```
php setup/scripts/migrate-kb-api.php
```

This adds the `can_read_faq` and `can_manage_faq` columns to the `api_key` table.
Fresh installations get these columns automatically from the installer schema.

Replace `%TABLE_PREFIX%` with your actual table prefix (default is `ost_`).

---

## Endpoints

### 1. Create Ticket

```
POST /api/tickets.(xml|json)
```

**Request body (JSON):**
```json
{
  "alert": true,
  "autorespond": true,
  "source": "API",
  "topicId": 1,
  "priorityId": 2,
  "name": "John Doe",
  "email": "john@example.com",
  "subject": "Test ticket",
  "message": "data:text/plain,Hello this is a test ticket",
  "attachments": [
    {
      "file.txt": "data:text/plain;base64,SGVsbG8gV29ybGQ="
    }
  ],
  "ip": "192.168.0.1"
}
```

**Response:** `201 Created` — Returns ticket number
```
201
201234
```

---

### 2. Update Ticket

```
POST /api/tickets/<number>.(xml|json)
```

Updates ticket metadata (topic, SLA, due date, source, status).

**Note:** `<number>` is the visible ticket number (e.g. `201234`), not the internal database ID.

**Request body (JSON):**
```json
{
  "topicId": 2,
  "slaId": 1,
  "duedate": "2026-12-31",
  "source": "Phone",
  "user_id": 5,
  "note": "Updated via API",
  "status_id": 3
}
```

| Field | Type | Required | Description |
|---|---|---|---|
| `topicId` | int | Yes | Help topic ID |
| `slaId` | int | No | SLA ID |
| `duedate` | string | No | Due date (YYYY-MM-DD) |
| `source` | string | No | Ticket source |
| `user_id` | int | No | Assign ticket to user |
| `note` | string | No | Internal change note |
| `status_id` | int | No | New ticket status ID (e.g. 2=Open, 3=Closed) |

**Response:** `200 OK` — Returns ticket number
```
200
201234
```

---

### 3. Post Reply to Ticket

```
POST /api/tickets/<number>/reply.(xml|json)
```

Posts an agent response to an existing ticket.

**Note:** `<number>` is the visible ticket number (e.g. `201234`), not the internal database ID.

**Request body (JSON):**
```json
{
  "alert": true,
  "message": "data:text/plain,This is an agent response",
  "attachments": [
    {
      "screenshot.png": "data:image/png;base64,iVBORw0KGgo..."
    }
  ]
}
```

| Field | Type | Required | Description |
|---|---|---|---|
| `message` | string | Yes | Reply body in RFC 2397 format |
| `alert` | bool | No | Send email alert (default: true) |
| `attachments` | array | No | File attachments |

**Response:** `201 Created` — Returns ticket number
```
201
201234
```

---

### 4. Post Internal Note

```
POST /api/tickets/<number>/note.(xml|json)
```

Posts an internal note to an existing ticket. Optionally changes ticket status at the same time via `note_status_id`.

**Note:** `<number>` is the visible ticket number (e.g. `201234`), not the internal database ID.

**Request body (JSON):**
```json
{
  "note": "data:text/plain,Investigated the issue — root cause identified",
  "title": "Investigation notes",
  "note_status_id": 3,
  "attachments": [
    {
      "debug.log": "data:text/plain;base64,RG9udCB0ZWxsIG15IGJvc3M="
    }
  ]
}
```

| Field | Type | Required | Description |
|---|---|---|---|
| `note` | string | Yes | Note body in RFC 2397 format |
| `title` | string | No | Note title |
| `note_status_id` | int | No | New ticket status ID (e.g. 2=Open, 3=Closed) |
| `attachments` | array | No | File attachments |

**Response:** `201 Created` — Returns ticket number
```
201
201234
```

---

### 5. Read Ticket

```
GET /api/tickets/<number>.(xml|json)
```

Reads a ticket's details and original message. Returns `403 Forbidden` if the ticket is closed.

**Note:** `<number>` is the visible ticket number (e.g. `201234`), not the internal database ID.

**Response:** `200 OK` — Returns ticket details

**JSON:**
```json
{
  "number": "202407-0042",
  "subject": "Cannot access email server after upgrade",
  "status": {
    "id": 2,
    "name": "Open",
    "state": "open"
  },
  "created": "2026-07-16 09:42:00",
  "original_message": {
    "body": "Hi, I can't access the company email since this morning's upgrade.",
    "date": "2026-07-16 09:42:00",
    "poster": "Jane Doe"
  }
}
```

**XML:**
```xml
<?xml version="1.0" encoding="UTF-8"?>
<ticket>
  <number>202407-0042</number>
  <subject>Cannot access email server after upgrade</subject>
  <status>
    <id>2</id>
    <name>Open</name>
    <state>open</state>
  </status>
  <created>2026-07-16 09:42:00</created>
  <original_message>
    <body>Hi, I can't access the company email since this morning's upgrade.</body>
    <date>2026-07-16 09:42:00</date>
    <poster>Jane Doe</poster>
  </original_message>
</ticket>
```

| Field | Type | Description |
|---|---|---|
| `number` | string | Ticket number |
| `subject` | string | Ticket subject |
| `status.id` | int | Status ID |
| `status.name` | string | Status name |
| `status.state` | string | Status state (open, closed, etc.) |
| `created` | string | Ticket creation date |
| `original_message.body` | string | Original message body |
| `original_message.date` | string | Message creation date |
| `original_message.poster` | string | Message author |

---

### 6. List Non-Closed Tickets

```
GET /api/tickets
```

Lists all non-closed tickets with their number, subject, status, and due date. Returns JSON only.

**Response:** `200 OK` — Returns ticket array

```json
{
  "count": 2,
  "tickets": [
    {
      "number": "202407-0042",
      "subject": "Cannot access email server after upgrade",
      "due_date": "2026-07-25 00:00:00",
      "status": "Open"
    },
    {
      "number": "202407-0041",
      "subject": "Request for new VPN credentials",
      "due_date": null,
      "status": "Open"
    }
  ]
}
```

| Field | Type | Description |
|---|---|---|
| `count` | int | Total number of tickets returned |
| `tickets[].number` | string | Ticket number |
| `tickets[].subject` | string | Ticket subject |
| `tickets[].due_date` | string/null | Due date (nullable) |
| `tickets[].status` | string | Status name |

---

### 7. Merge Duplicate Tickets

```
POST /api/tickets/<number>/merge.(xml|json)
```

Merges one or more duplicate tickets into the specified target ticket. The target ticket becomes the parent, and the specified tickets become children. This is useful for monitoring tools that create periodic alerts for the same issue.

**Note:** `<number>` is the visible ticket number (e.g. `201234`), not the internal database ID.

**Request body (JSON):**
```json
{
  "tids": ["202407-0042", "202407-0041"],
  "merge_type": "combine",
  "child_status_id": 3,
  "parent_status_id": 2,
  "participants": "all",
  "delete_child": false,
  "move_tasks": true
}
```

| Field | Type | Required | Description |
|---|---|---|---|
| `tids` | array | Yes | Array of ticket numbers to merge as children |
| `merge_type` | string | No | `combine` (merge content) or `visual` (link only). Default: `combine` |
| `child_status_id` | int | No | Status ID to set on child tickets (default: 3 = Closed) |
| `parent_status_id` | int | No | Status ID to set on parent ticket (default: 0 = unchanged) |
| `participants` | string | No | `all` to include all collaborators, `none` to exclude. Default: `all` |
| `delete_child` | bool | No | Delete child tickets after merge. Default: `false` |
| `move_tasks` | bool | No | Move tasks from children to parent. Default: `true` |

**Response:** `200 OK` — Returns parent ticket number
```
200
202407-0043
```

---

### 8. Knowledge Base API

Full CRUD for KB FAQs and categories. Write operations (`create`, `update`, `delete`)
require an API key with **Can Manage Knowledge Base** enabled **and** a mapped staff member.
Read operations require **Can Read Knowledge Base**.

#### 8.1 KB FAQ endpoints

```
GET    /api/kb/faqs.(json|xml)          List all FAQ articles
GET    /api/kb/faqs/<id>.(json|xml)     Read a single FAQ article
POST   /api/kb/faqs.(json|xml)          Create a new FAQ article
POST   /api/kb/faqs/<id>.(json|xml)     Update an existing FAQ article
DELETE /api/kb/faqs/<id>.(json|xml)     Delete an FAQ article
```

**FAQ fields:**

| Field | Type | Create | Update | Description |
|---|---|---|---|---|
| `question` | string | Yes | No | FAQ question / title |
| `answer` | string | Yes | No | FAQ answer body |
| `category_id` | int | Yes | No | Owning KB category ID |
| `ispublished` | int | No | No | Visibility: `1` public, `2` staff-only, `3` private (`FAQ::VISIBILITY_*`) |
| `keywords` | string | No | No | Search keywords |
| `notes` | string | No | No | Internal notes |
| `topics` | array | No | No | Help topic IDs to associate |

**Create FAQ request body (JSON):**
```json
{
  "question": "How do I reset my password?",
  "answer": "Go to Login → Forgot your password? and follow the instructions.",
  "category_id": 2,
  "ispublished": 1,
  "keywords": "password reset",
  "notes": "",
  "topics": [1, 3]
}
```

**Create response:** `201 Created`
```json
{
  "faq_id": 15,
  "question": "How do I reset my password?"
}
```

**Update FAQ request body (JSON):** all fields optional; omitted fields keep
their current values.
```json
{
  "question": "How do I reset my account password?",
  "answer": "Updated answer body.",
  "category_id": 3
}
```

**Update response:** `200 OK` — returns `faq_id` and updated `question`.

**Delete response:** `200 OK`
```json
{
  "deleted": 15
}
```

#### 8.2 KB Category endpoints

```
GET    /api/kb/categories.(json|xml)            List all categories
GET    /api/kb/categories/<id>.(json|xml)       Read a category (+ children + FAQs)
POST   /api/kb/categories.(json|xml)            Create a new category
POST   /api/kb/categories/<id>.(json|xml)       Update an existing category
DELETE /api/kb/categories/<id>.(json|xml)       Delete a category
```

**Category fields:**

| Field | Type | Create | Update | Description |
|---|---|---|---|---|
| `name` | string | Yes | No | Category name |
| `description` | string | No | No | Category description |
| `ispublic` | int | No | No | Visibility: `1` public, `2` staff-only, `3` private (`Category::VISIBILITY_*`) |
| `pid` | int | No | No | Parent category ID (0 = top-level) |
| `notes` | string | No | No | Internal notes |

**Create category request body (JSON):**
```json
{
  "name": "Networking",
  "description": "Articles about networks, VPN and Wi-Fi.",
  "ispublic": 1,
  "pid": 0,
  "notes": ""
}
```

**Create response:** `201 Created`
```json
{
  "category_id": 8,
  "name": "Networking"
}
```

**Update category request body (JSON):** all fields optional; omitted fields keep
their current values.

**Delete response:** `200 OK`
```json
{
  "deleted": 8
}
```

---

### 9. Monitoring Metrics (Prometheus)

```
GET /api/metrics
```

Returns all monitoring metrics in the [Prometheus text exposition format](https://prometheus.io/docs/instrumenting/exposition_formats/). Scrape it with Prometheus, Grafana Agent, VictoriaMetrics or any compatible scraper. Requires `can_read_tickets` on the API key. Responses are never cached.

**Request headers:**
```
X-API-Key: <key>
```

**Example response:**
```
# HELP osticket_info osTicket build information
# TYPE osticket_info gauge
osticket_info{version="1.18.5.2"} 1
# HELP osticket_tickets Number of tickets grouped by status state
# TYPE osticket_tickets gauge
osticket_tickets{state="open"} 12
osticket_tickets{state="pending"} 5
osticket_tickets{state="resolved"} 30
osticket_tickets{state="closed"} 1200
# HELP osticket_tickets_created_total Total number of tickets ever created
# TYPE osticket_tickets_created_total counter
osticket_tickets_created_total 1247
# HELP osticket_tickets_opened Number of tickets created within a rolling window
# TYPE osticket_tickets_opened gauge
osticket_tickets_opened{window="today"} 4
osticket_tickets_opened{window="24h"} 9
osticket_tickets_opened{window="7d"} 43
# HELP osticket_tickets_in_progress Tickets in the active work queue (status state "open")
# TYPE osticket_tickets_in_progress gauge
osticket_tickets_in_progress 12
# HELP osticket_tickets_due_in_7_days Active tickets due within the next 7 days
# TYPE osticket_tickets_due_in_7_days gauge
osticket_tickets_due_in_7_days 7
# HELP osticket_tickets_overdue Active tickets whose due date has already passed
# TYPE osticket_tickets_overdue gauge
osticket_tickets_overdue 3
```

| Metric | Type | Description |
|---|---|---|
| `osticket_info` | gauge | Build info (`version` label) |
| `osticket_tickets` | gauge | Ticket count per status `state` (`open`, `pending`, `resolved`, `closed`) |
| `osticket_tickets_created_total` | counter | Total tickets ever created |
| `osticket_tickets_opened` | gauge | Tickets created in window `today` / `24h` / `7d` |
| `osticket_tickets_active` | gauge | Tickets neither resolved nor closed |
| `osticket_tickets_in_progress` | gauge | Work queue (status state `open`) |
| `osticket_tickets_unassigned` | gauge | Active tickets with no agent and no team |
| `osticket_tickets_due_in_7_days` | gauge | Active tickets due within the next 7 days |
| `osticket_tickets_overdue` | gauge | Active tickets past their due date |
| `osticket_tickets_overdue_flagged` | gauge | Active tickets flagged `isoverdue` by osTicket |
| `osticket_tickets_without_due_date` | gauge | Active tickets with no due date |
| `osticket_tickets_resolved` / `_closed` | gauge | Tickets in a resolved / closed status |
| `osticket_scrape_timestamp_seconds` | gauge | Unix time the metrics were collected at |

Due dates use `COALESCE(duedate, est_duedate)` — the effective due date osTicket itself uses.

---

### 10. Monitoring Snapshot (JSON)

```
GET /api/metrics.json
```

Returns the same metrics as a JSON snapshot plus a daily series and an optional ticket list — designed for the [Grafana Infinity](https://grafana.com/docs/plugins/yesoreyeram-infinity-datasource/latest/) data source (stat panels, tables, time series with auto refresh). Requires `can_read_tickets`.

**Query parameters:**

| Param | Default | Description |
|---|---|---|
| `days` | `30` | Length of the `opened_per_day` series (1–90) |
| `limit` | `200` | Max rows in the ticket list (0–1000) |
| `list` | `in_progress` | `in_progress` (state `open`), `all_open` (not resolved/closed), or `none` |

**Example request:**
```
GET /api/metrics.json?days=30&list=in_progress
X-API-Key: <key>
```

**Example response (abridged):**
```json
{
    "generated_at": "2026-12-10 15:00:00",
    "version": "1.18.5.2",
    "metrics": {
        "tickets_opened_total": 1247,
        "tickets_opened_today": 4,
        "tickets_opened_24h": 9,
        "tickets_opened_7d": 43,
        "tickets_open": 12,
        "tickets_pending": 5,
        "tickets_resolved": 30,
        "tickets_closed": 1200,
        "tickets_active": 17,
        "tickets_in_progress": 12,
        "tickets_unassigned": 6,
        "tickets_due_in_7_days": 7,
        "tickets_overdue": 3,
        "tickets_overdue_flagged": 2,
        "tickets_without_due_date": 4,
        "tickets_by_state": { "open": 12, "pending": 5, "resolved": 30, "closed": 1200 }
    },
    "opened_per_day": [
        { "date": "2026-11-11", "count": 0 },
        { "date": "2026-11-12", "count": 6 },
        { "date": "2026-12-10", "count": 4 }
    ],
    "tickets": [
        {
            "number": "OST-1001",
            "subject": "Can't log in",
            "status": "Open",
            "state": "open",
            "priority": "High",
            "assignee": null,
            "assigned": false,
            "department": "Support",
            "overdue": true,
            "unanswered": true,
            "due_date": "2026-12-08 09:00:00",
            "created": "2026-12-01 09:00:00",
            "updated": "2026-12-09 10:00:00",
            "url": "https://help.example.com/scp/tickets.php?id=42"
        }
    ],
    "days": 30,
    "list": "in_progress"
}
```

`opened_per_day` is zero-filled so Grafana can plot a continuous series. `tickets` is empty when `list=none`.

**Authentication:** both endpoints accept `X-API-Key: <key>`, `Authorization: Bearer <key>`, or HTTP Basic with the API key as the username (`curl -u <key>:`).

See [`docs/monitoring/GRAFANA.md`](../docs/monitoring/GRAFANA.md) for the full Grafana setup guide and a ready-made dashboard.
---

## Error Responses

| Code | Meaning |
|---|---|
| 400 | Bad request — invalid or missing data |
| 401 | Unauthorized — missing/invalid API key or insufficient permissions |
| 403 | Forbidden — key lacks required permission, or ticket is closed (GET endpoint) |
| 404 | Ticket not found |
| 415 | Unsupported content type |
| 500 | Internal server error |

---

## Prerequisites

1. Run the migration SQL scripts on existing installations:
   - `setup/scripts/migrate-api-update-v1.sql`
   - `setup/scripts/migrate-api-read-v2.sql`
2. Associate API keys with staff members (via the **Mapped Staff** dropdown in `Admin Panel → Manage → API Keys → Edit`)
3. Enable **Can Read Tickets** on API keys that need read/list access
4. Enable **Can Update Tickets** on API keys that need update/reply/note access
