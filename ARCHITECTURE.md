# Architecture
## Stack
- **Plain PHP:** required language, small enough to explain line by line, runs on XAMPP.
- **SQLite:** no database server; one write lock makes one-time use easy to guarantee. Single server only.
- **Server-rendered HTML:** no JavaScript needed.

## Overview
```mermaid
flowchart LR
  C[Customer] --> I[public/index.php]
  O[Owner] --> A[public/admin.php]
  I --> L[src/loyalty.php rules]
  A --> L
  L --> D[(SQLite)]
  A -->|CSV of codes, once| P[Box printer]
```
## Redeeming a code
```mermaid
sequenceDiagram
  participant C as Customer
  participant S as PHP
  participant D as SQLite
  C->>S: code + CSRF token
  S->>D: BEGIN IMMEDIATE
  S->>D: check hold, attempt limits, daily limit
  S->>D: find code by keyed hash
  alt active and unused
    S->>D: mark used, add ledger row
  else
    S->>D: record failed attempt
  end
  S->>D: COMMIT
  S-->>C: result
```
## Data model
```mermaid
erDiagram
  products ||--o{ batches : has
  batches ||--o{ codes : contains
  customers ||--o{ codes : redeems
  customers ||--o{ ledger : has
  customers ||--o{ claims : makes
  rewards ||--o{ claims : for
```
Columns are in `src/schema.sql`. `events` records attempts and owner actions. A balance is the sum of
ledger rows, so every change is traceable.

## Security
- Codes stored as HMAC-SHA256 with `CODE_SECRET`; passwords with `password_hash`.
- Single use and stock are enforced inside `BEGIN IMMEDIATE` transactions.
- Same error for unknown, used and blocked codes.
- CSRF tokens, prepared statements, escaped output, Content Security Policy.
- Limitations: no OTP, one owner password, no HTTPS unless the host provides it.
