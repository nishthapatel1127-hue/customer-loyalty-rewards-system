# Assumptions
| Gap | Choice | Why / trade-off |
|---|---|---|
| Proof of purchase | Unique secret code inside each box, under a seal or scratch layer | No receipts to check by hand. It proves possession of the code, not payment. |
| Printing | Owner downloads a CSV once; the printer applies codes | Plain codes are never stored. A lost file means blocking the batch and generating another. The file must be kept secret. |
| Theft before sale | Batches start inactive; owner activates when shipped and can block | Blocking does not remove points already earned. |
| Code format | 12 random characters, no 0/O/1/I/L | Easy to type, impractical to guess. |
| Customer identity | Mobile number (Indian 10-digit) and password | No OTP: no SMS service. Numbers are not verified, so one person can open several accounts. |
| Forgotten password | Not built | Needs OTP or an owner reset process. |
| Points | Set per product, fixed for a batch when generated | Later price changes do not alter printed boxes. |
| Expiry | Codes and points do not expire | Simpler; the owner may want expiry later. |
| Rewards | Physical items; owner approves each claim and hands it over | A manual check before anything leaves the factory. Delivery is outside the system. |
| Rejected claim | Points and stock are returned | |
| Wrong codes | 5 per account or 30 per IP in 15 minutes | Shared networks share the IP limit. |
| Daily limit | 20 codes per account | Bulk buyers or retailers may need more. |
| Login limit | 5 failures per number in 15 minutes | Someone can deliberately lock another person out for 15 minutes. |
| Owner access | One password from `.env` | No separate staff accounts or two-factor login. |
| Privacy | Name, number and history only, with consent | No self-service deletion; no retention period yet. |
| Timezone | Asia/Kolkata, configurable | |
| Scale | One server; up to 5000 codes per batch | Dashboard shows the latest 100 claims and customers, without paging. |
