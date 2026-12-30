# 18 · Offices and the client portal

An accounting office works on the site with its team and its clients. Each office's data is its own; a client sees only their company.

## Offices and sign-in

- An **office** (`offices`) has a **code** (2–20 lowercase letters, digits, dashes). Sign-in takes the **office code, username and password**. A username is unique *inside* its office (`users (office_id, username)`), so two offices can both have `sara`.
- A wrong code, username or password gets the same answer; a disabled office or account is told why. The sign-in link `…/login?office=<code>` fills the code in (it is what a client is sent).
- The migration made the first office, **`main`** (the *platform* office), and moved every existing user, company, report and classification run into it. Existing users sign in with code `main`.
- Sign-up (`/register`) asks for the office's code; the account waits for **that office's** admin. A client has no sign-up: the accountant makes their login.
- Make more offices from the app (platform office: **المكاتب**, `offices.manage`: name, code, first admin) or the command line:

```bash
php artisan office:create delta "مكتب دلتا"
php artisan users:create-admin dana --office=delta     # asks for the password
```

- Only the platform office may hold `roles.manage` and `offices.manage` (roles are shared by all offices): `User::PLATFORM_ONLY`. The classification memory, taxonomy and synonyms are shared knowledge too.

## What an office's data is

`companies`, `financial_reports` and `classification_runs` carry `office_id`; with `BelongsToOffice` a signed-in user sees and creates only their office's rows (a global scope). Another office's company, report or run is a **404**, on pages and on the API. Without a signed-in user (queue jobs, commands) nothing is filtered. The users page lists the office's own staff only (clients' logins are managed from the client's page).

## The main portal (البوابة الرئيسية) — `/clients`

For `clients.view`: the office's clients as cards (progress of the checklist for the client's latest year, documents waiting for review, new messages, whether the client has a login); the office code to give to the team and the clients. `clients.manage`:

- **New client** (`/clients/new`): the company (Arabic name, English name, CR number), the client's **username and password** (a generator suggests one; shown once after saving), and optionally the audit checklist for a year.
- **A client's page** (`/clients/{company}`): the checklist by section for a year; the client's login (new password, switch off/on, or make one for a company that has none); add a request of your own; apply the checklist again (lines already requested stay).
- On each request: files (client's and the office's), **accept**, **send back with what to change**, **not applicable**, **reopen**, **delete**, and its chat.

## The checklist

`config/audit_requirements.php` — the 80 lines of the audit engagement letter (متطلبات أعمال المراجعة) in 18 sections, each `[title, format, optional]`; `{year}` becomes the chosen year. Applying it to a client makes one `document_requests` row per line, numbered as in the letter. Edit the config to change what every new client is asked.

Request status: `pending` → (client uploads) `uploaded` → `accepted` or `returned` (with a note, which is also posted in the request's chat) → the client uploads again → `uploaded`. `not_applicable` can be set by either side (a client's «لا ينطبق»; an accepted document can't be declared).

## The client's portal — `/portal`

A client's user holds only `portal.use` (the role «عميل», `roles.is_client`; `users.company_id` ties the login to its company). They see their company's requests (what's asked of them first), upload files (several at once; `xlsx xls csv pdf doc docx jpg png zip txt`, up to `PORTAL_MAX_FILE_KB`, default 20 MB), say «not applicable», read the accountant's note on a returned document, and chat. Files are kept on the private disk and served only through `/portal/files/{id}` or `/clients/{company}/files/{id}`, after checking the company: a client can't reach another client's file, nor another office's.

## Chat

`client_messages`: the general thread of a client, or one request's. `public/js/portal/chat.js` polls `…/messages?request=&after=` every 4 s while the page is open and shows text with `textContent` only. What the other side wrote is marked read when the thread is shown; unread counts show on the menu, the client cards and each request's chat button. Uploads and reviews appear in the thread as grey event lines.

## Code

| What | Where |
|---|---|
| Models | `Office`, `DocumentRequest`, `ClientFile`, `ClientMessage`; trait `Concerns/BelongsToOffice` |
| Rules (status changes, uploads, unread, checklist) | `App\Services\Portal\Workspace` |
| Controllers | `Portal/ClientController` (office), `Portal/PortalController` (client), `Portal/WorkspaceController` (files + chat for both), `Admin/OfficeController` |
| Pages | `resources/views/portal/*`, `admin/offices`; `public/css/portal.css`, `public/js/portal/chat.js`; words in `lang/{ar,en}/portal.php` |
| Tests | `tests/Feature/ClientPortalTest.php` |

## Working papers and recalculations (2026-11-10)

Applying the checklist to a client also adds the **working papers** the client fills and sends back, so the accountant can review them against the contracts and documents behind the figures.

- **The papers** (`resources/working-papers`, listed in `config/working_papers.php`): the firm's 16 blank forms (sales cut-off, bank / customer / supplier confirmations, inventory, PPE additions and movement, depreciation and payroll analytics, investment property, equity method, prepaid expenses, equity, loans, unrecorded liabilities). Each becomes a request in the section «أوراق العمل»: the form is attached by the office, and what to fill is said in plain words, **read from the form itself** (`WorkingPaperReader::read`: title, purpose, entity and period fields, questions, test steps, the sample table's columns and how many samples). Any paper laid out like these is understood the same way.
- **The recalculations** (`config/recalculations.php`, `Recalculations`): end-of-service benefit (Labour Law arts. 84–85, resignation shares by length of service, the firm's 5-year boundary of 1826 days), depreciation (cost × rate × days since purchase, less the opening accumulated depreciation, capped at cost), prepaid expenses (contract value × days left after the period end ÷ contract days), the receivables allowance (balance by age band × the band's rate, set in the paper's header; plus a specific allowance) and payroll (net pay in the payroll against the payment file and the bank statement). The blank form is made from the definition (its formulas show the result in Excel too).
- **When the client sends a copy back** it is read and said so in the request's chat, and kept on the request (`document_requests.analysis`) for the accountant: for a paper, how far it is filled (entity fields, unanswered questions, samples used and incomplete, the paper's own differences and coverage, the conclusion); for a recalculation, the recalculation row by row against the books, the total against the trial balance figure typed in the paper (rows missing), and what is missing. No AI: the paper's formulas and the methods above do the arithmetic.
- **A request of the accountant's own**, outside the checklist and the papers, is added from the client's page (`requests.store`: section, title, format, optional) and works like any other.
- Not yet: the other three firm sheets (service benefit, fixed assets, rents) carry client data and were used only to check the methods; the equity, equity-method and payroll-analytics papers have no sample table to read (only their fields and questions); the receivables allowance rates are defaults to the accountant's judgement.

## The AI reviews what the client uploads (2026-11-10)

The accountant no longer reviews every file: when a client uploads, the AI does (`DocumentReviewer`, job `ReviewClientFile`, queued like the other AI jobs).

- **It recognises the document by the words printed on it** (a commercial registration says «سجل تجاري», a statement «كشف حساب»), and says which of the client's requests for that year it answers. It is given the list of the client's requests (`[id] title (section)`), the file (PDF and images go as they are, Excel/CSV/Word as text) and never the company's name. It copies what the document shows: its own title, the company, the registration number, the year, the dates (issue, expiry), the issuer, whether a signature or stamp is visible, the key totals, one summary sentence. It never decides.
- **PHP decides from that copy** (`judge`, pure): *ok* — the right document for this request; *other_request* — it answers one other request (the file is **moved** there and judged again); *mismatch* — it answers none or several; *unreadable*; or problems: another company (name matches neither of the client's, registration number isn't theirs), the wrong year (when the request names one), expired, unsigned where the request asks for an approved or signed copy.
- **What follows** (`portal.ai_review`, env `PORTAL_AI_REVIEW`): `auto` (default) accepts a request when all its files are fine and sends it back with the problems in its note (the client sees them) otherwise; `suggest` keeps the verdict and says it in the chat, changing nothing; `off` never asks the AI. The AI's lines in the chat carry its own name (kind `ai`) and count as unread for the other side. The accountant sees every verdict on each file (type, what it read, issues) and can reopen or accept anything.
- **Working papers and recalculations** are judged from their own analysis in the same way: entity fields missing, an empty paper, incomplete rows, unanswered questions, differences left unexplained, a total that doesn't tie to the trial balance → back to the client with exactly that; a complete paper without differences → accepted.
- **When the AI can't be asked** (a provider failure), the file stays in the accountant's tray as before and the client is told the accountant will review it.
- Files of a kind it can't read (zip) are left to the accountant. Cost: one request per file; an answer is kept by the file's content, so the same file is never asked twice.

## Picking what the client uploaded (2026-11-10)

The accountant no longer downloads a client's file to upload it again. Wherever a file is uploaded for a client there is a second way in: «اختار من الملفات اللي رفعها العميل».

- **Where:** the classifier page (the trial balance: pick the company, and its files appear under the drop area; the run is made with that company, so a report from it starts with the company chosen), the report wizard's prior-year step (last year's issued statements) and step 1 (the articles of association).
- **The list** (`GET /clients/{company}/files?purpose=trial_balance|prior_statements|articles`, `clients.view`, `ClientFileSource::forPurpose`): the client's uploads whose kind can serve the purpose (xlsx/xls/csv for a trial balance, xlsx/xls/pdf for last year's statements, pdf for the articles), the likeliest first: the request that names the purpose (e.g. «ميزان مراجعة»), then the AI reviewer's verdict (fine before remarks), the request accepted, the newest. The likeliest named one is `suggested` and outlined; the accountant confirms by clicking. Each row says its name, request and year, what the AI read it as, the date and the AI's verdict. A file the AI sent back stays listed, marked.
- **How it is used:** `client_file_id` in place of `file` on `POST /api/v1/classify/jobs` (and `/trial-balance`), `POST …/prior-year/statements-file` and `POST /companies/{id}/articles`. `ClientFileSource::attach` copies the file into the request as the uploaded `file`, so each endpoint's own validation and pipeline run unchanged (a pdf is still not a trial balance). The portal's file is untouched. A file that isn't there, isn't a client's, or belongs to another office is a 422.
- **The checklist** gained a last section, «مستندات إعداد القوائم المالية», with line 81: last year's issued statements (PDF or Excel), so there is a request to pick from. Added last so no existing number moves; «apply the checklist» adds it to clients that already have the 80.
- **The checklist** gained «إعادة الاحتساب» (2026-12-19), lines 82–96: every file the five recalculations read (end of service, depreciation, prepaid, doubtful debts, payroll), in the form they need it, each titled with its recalculation. Added last, like line 81. A client that already has the list gets them by applying the checklist again, or one by one from the «إعادة الاحتساب» tab (each numbered as in the checklist, never twice). `config/recalculations.php` `guide` finds each line by words of its title; keep them when rewording.
  - Since 2026-12-20 **every** line of this section is optional («إن وجد»). A recalculation is prepared from whatever has been uploaded: its own requests first, and the paper's sections (`config/paper_sources.php`) when none of them has a file. The rows the AI reads from each file are merged by employee, asset, contract or customer, so one file fills the columns another lacks (the payroll sheet's net pay and the bank's amount end up on one row). A row is never doubled across files, while two rows of one name in the same file stay two. Columns that no file gives stay empty, and the paper's notes name the main files that weren't uploaded. One file per recalculation (payroll two) is still marked «الأهم» and read first. The books' balance comes from the trial balance.

## A client, its company and its registration (2026-11-11)

A client is the person or firm the office works for; its company is identified by its **commercial registration number**.

- **New client** (`/clients/new`): the client's name and email; the company's name in Arabic and in English; the fiscal year as a period (from day-and-month to day-and-month, the end follows the start by itself and must be exactly a year: `Company::isAYear`); the **commercial registration** (PDF or picture) and the **articles of association** (PDF); then the login and the checklist as before. Nothing is typed for the registration number.
- **The AI reads the registration** (`CommercialRegistrationReader`): it says whether the file is a commercial registration (by its words) and copies the number, the name, the activity, the city, the dates as printed; PHP checks it is a registration and the number is ten digits (an unreadable file, another kind of document or no number is refused with what to fix). The number becomes the company's `cr_number`; the activity, city, unified number and the issue dates (Gregorian and Hijri) fill the profile where empty; the file and what was read are kept on the company (`profile.registration`). A registration whose company name differs from the typed names is *said*, not refused.
- **The contract is read** with the same service as before (`ArticlesOfAssociation::store`): the partners, their nationality and shares. A failed reading keeps the client and says to upload the contract again.
- **One company, one client, per office:** the number is unique inside an office (`unique (office_id, cr_number)`; another office may have the same company). A number already held is refused, naming the client it belongs to; the same holds on the API (`POST` / `PATCH /companies`). The email is not unique (one person can own several companies); it is kept on the company and on the login where no other login has it.
- **The list** shows the client's name first and under it the company and its registration number; the client's page shows the client, the company, the registration, the email and the fiscal period, with links to the two files and «تعديل البيانات».
- **Editing** (`/clients/{company}/edit`, `clients.manage`): every detail, the registration number (to correct a misreading: ten digits, not another client's), and a new registration or contract (read again; the registration file's number wins over a typed one). The login's name and email follow. The login's password and switch stay on the client's page.
- Companies made before: their client's name is the login's name (else the company's), the fiscal start is the day after the end. Two companies of one office already sharing a number (listed by `php artisan clients:duplicates`) keep working; the unique index waits until one is fixed.
## Requests follow the fiscal period (2026-11-11)

Every request is for a period, the company's fiscal year: `document_requests.period_start` / `period_end` (`year` is the year the period ends in). The checklist is applied for the year a period *ends* in, and the period is worked out from the company's fiscal year (`Company::periodEndingIn`): for a 1 July – 30 June company, 2025 is 1 July 2024 to 30 June 2025. The titles say the period's end (`{end}` in `config/audit_requirements.php`: «30 يونيو 2025», no longer a fixed «31 ديسمبر»), the client's page and the client's portal show the period, the new-client form shows it as the year is chosen, and the AI reviewer accepts a document whose year the period spans (`DocumentReviewer::judge`). The pickers of the accountant's side prefer the files of the period the report is for. Earlier requests got the period their year and their company's fiscal year give.

## The third way in: one compressed file (2026-11-11)

Besides uploading each file to its request, the client (or the office for the client) can upload **one compressed file**: «ارفع كل ملفاتك في ملف واحد» on the client's portal and on the client's page (`portal.archive`, `clients.archive`; zip, rar, 7z, tar, gz up to `PORTAL_MAX_ARCHIVE_KB`, for a year the company has requests for).

- **Unpacking** (`ArchiveExtractor`): a zip by PHP, the rest by 7-Zip (`ARCHIVE_TOOL` or the first of `portal.archive_tools` found; without one a rar/7z fails with a plain message, a zip always works). Harmless by construction: sizes and counts are checked before anything is written (`portal.archive_max_unpacked_mb`, `archive_max_files`), the extraction is bounded while writing, a name with «..», an absolute path or a link is dropped, so are hidden and system files (`__MACOSX`, `.x`, `Thumbs.db`, `~$`), an archive inside, empty files and any kind the portal doesn't take; a password-protected archive is refused. A zip name PHP can't read as UTF-8 is read as Windows Arabic (CP1256).
- **Sorting** (`ArchiveSorter`, job `SortClientArchive`): the AI sees only the files' names and folders and the client's requests for the year, and names for each the request it answers (`confident` only when the name clearly says; ids it invents are ignored). PHP then puts each file in that request as the client's upload (the request is back in the accountant's tray) and says so in the request's chat, and a summary line in the general chat. A file the names don't place goes to a request of its own, «ملفات من ملف مضغوط (لسه من غير تصنيف)» (`paper = unsorted`, optional, never asked of the client, open only while it holds files), where the **content review** (the AI reviewer, reading each file) moves it to the request it answers when it can. The unsorted request is never accepted nor sent back; what stays in it waits for the accountant.
- **What the client sees** on the portal: each archive with its status (waiting, unpacking and sorting, sorted, failed), how many files went to their requests, how many are unsorted, what was skipped and why; a failure says what to do (a password, a rar the server can't open, too many files). The page refreshes while an archive is being worked on. Working papers inside an archive are read like ones uploaded to their request; the content reviews of all the files start when the sorting ends (the accountant's own upload is not reviewed).
- Verified with 7-Zip on a 7z and a tar of Arabic-named files, and the real AI placed the trial balance, the registration, a bank statement and a payroll by their names (a lease and a medical-insurance policy had no request, so they waited for the content review).

### The period is a date to a date, with their years (2026-11-11)

The client's fiscal period is typed as **two real dates** (`companies.period_start` / `period_end`, e.g. 1/7/2025 to 1/7/2026), not a day-and-month. The accountant types both dates by hand (nothing is proposed or filled in); the end must be after the start and the period no longer than 400 days. No separate year is asked: the checklist is for the period typed, its year being the year the period ends in. The requests of that year are for exactly those dates; the next year's are the same period a year on (`Company::periodEndingIn`). The company's recurring start and end (day and month) follow the dates, and a new report starts from the company's period. The API's Company shows `period_start` and `period_end`. (This replaces the earlier rule that the end had to be the day before the start.)

## A client's file: seven steps in a side menu (2026-11-11)

Opening a client shows a side menu with the steps of their file, in this order, each marked done or not (`ClientSteps`): **1** the client's details and period (the edit page), **2** the commercial registration (`/clients/{id}/registration`: what the AI read, its expiry, a new one to replace it), **3** the articles of association (`/articles`: the partners, nationality group, ownership, the Saudi/Gulf share that zakat uses, a new contract to replace it), **4** the trial balance, current and previous if any (`/trial-balance`: what the client uploaded under each period with the AI's verdict, «classify» on a picked file, the client's classifications and «prepare the financial statements» on a classified one), **5** last year's financial statements (`/prior-statements`: the client's files, and for each set of statements the links to its «previous year» and «opening balances» steps), **6** the financial statements (`/statements`: the client's statements, and new ones from a classified trial balance), **7** zakat (`/zakat`: the ownership shares and each statement's zakat step). Below the steps, «الطلبات والمحادثة» is the client's own page (requests, chat, compressed files). Replacing the registration or the articles needs `clients.manage`; every page needs `clients.view`; another office's client is a 404 and a client's own login cannot open them. The program's financial-statements document is called «القوائم المالية» throughout the interface, never «تقرير».

## Deleting a client (2026-11-11)

`DELETE /clients/{id}` (`clients.delete`; the client's name is typed to confirm; the button is at the bottom of the client's page) removes the client for good with everything of theirs (`ClientEraser`): the company and its profile, the login, every request, file, message and compressed file, the registration and the articles, the financial statements with their versions and the files they were made from, the trial balances uploaded for the company (unless another company's statements stand on one), and the files on the private disk with what the AI kept of them (by content). The classification memory, taxonomy and synonyms are shared knowledge and stay.

### The opening balances and zakat live in the client's file (2026-11-11)

When a set of financial statements has a company, the wizard no longer holds the steps «مطابقة الأرصدة الافتتاحية» and «الزكاة وضريبة الدخل»: they are steps of the client's file. Step 5 (`/clients/{id}/prior-statements`) shows the client's uploaded statements and, below them, the **opening-balances comparison** itself; step 7 (`/clients/{id}/zakat`) shows the owners' shares and the **zakat step** itself. Both are the wizard's own step modules running alone (`FinancialReportPagesController::embeddedConfig`: `steps: [step]`, `embedded: true`, no header or step bar) on the chosen statements (`?report=`, else the latest; a picker when the company has several). Every link to a step that is not in the page — from the side panel's checks, the «next»/«back» buttons — goes through `step_urls` (`ctx.go` in `wizard.js`): to the client's page for these two steps, back to the wizard for the others. Statements with no company keep all nine steps in the wizard.

### The main side menu (2026-11-11)

Sections and links are in `Navigation`, their names and the plain-words line under each in `lang/*/nav.php`: **العمل** (العملاء، بوابتي، ميزان المراجعة، القوائم المالية), **ضبط التصنيف** (ذاكرة التصنيف، الحسابات المحفوظة، قواعد التبويب، دليل التصنيفات، مرادفات بنود القوائم), **للمطورين** (الواجهة البرمجية), **الإدارة**. The pages carry the same names.

### Where the steps are (2026-11-11, the accountant's arrangement)

- **The client's side menu** (inside a client) holds only **1 بيانات العميل والفترة، 2 السجل التجاري، 3 عقد التأسيس**, and under them «الطلبات والمحادثة».
- **The main side menu** holds, under **العمل**: العملاء، بوابتي (a client's login), then **4 ميزان المراجعة، 5 القوائم المالية السابقة، 6 القوائم المالية، 7 الزكاة** (`/work/trial-balance`, `/work/prior-statements`, `/work/statements`, `/work/zakat`; `clients.view`). A work step is about one client: the one in `?client=`, else **the client opened last** (remembered in the session by `RememberClient`, named under the work section of the menu as «العميل الحالي»). With none, the step asks which client (a searchable list) and goes on to the same step for them. «تغيير العميل» (`?change=1`) forgets the choice. Another office's client is never taken.
- On a work step the page has a **bar naming the client** with the four steps as numbered chips (4 to 7, with ✓ when done), a link to the client's file and «تغيير العميل»; the same pages are also at `/clients/{id}/trial-balance` etc.
- The most specific link is the one lit in the menu (`Navigation::activeHref`). Whoever may not see clients keeps «ميزان المراجعة» (the classifier) and «القوائم المالية» (the list) as before. The classifier is reached from step 4 («رفع ميزان من جهازك») and the list of all statements from step 6.

### Requirements, working papers and recalculation: prepared by the AI (2026-11-12)

- The main side menu continues after zakat (**الزكاة الشرعية وضريبة الدخل**, step 7) with **8 المتطلبات** (what is asked of the client: the client's page of requests and chat, moved out of the client's own menu), **9 أوراق العمل** and **10 إعادة الاحتساب**. All are about the client opened last, like steps 4–7 (`/work/requirements`, `/work/working-papers`, `/work/recalculation`; the same pages are at `/clients/{id}/working-papers` and `/recalculation`).
- **Neither the client nor the accountant makes a paper.** The checklist no longer asks the client for the 16 working papers and 5 recalculations. The client only sends the documents (the requirements). `PaperMaker` (job `PreparePaper`, table `prepared_papers`) does the rest: for each paper it reads the client's uploads of the sections named in `config/paper_sources.php` (one AI call per document, kept by the file's hash), COPIES the rows the paper asks for and the books' figure from the trial balance (never calculates, never invents; what a document does not show is null and goes to the notes), writes them into the firm's form, and `Recalculations::analyse` / `WorkingPaperReader::analyse` recalculate and compare with the books in PHP.
- A paper with no document yet is «بانتظار مستندات العميل» (the AI is not asked) and links to the requirements. «إعداد جميع الأوراق» or one paper's button starts the AI on a queue worker (`php artisan queue:work`); the page shows the documents read so far and reloads when done. The prepared paper downloads as xlsx. Only `clients.manage` starts it; `clients.view` looks and downloads.

### Following the client up by email (2026-11-18)

`FollowUp` (table `client_emails`, panel on the requirements page, step 8): the AI finds what is missing and writes the email, the office reads and sends it, the reply is read by the AI.
- **Missing** = the client's open requests (not sent, or sent back) for the year. **Draft:** the AI sees them and the trial balance and writes the subject, intro, a reason per document (e.g. a loan balance → the loan agreement) and up to 3 questions; the list itself is built by PHP from the requests (the AI cannot add or drop a document). Nothing is sent without the office's click.
- **Send:** a raw email to `companies.client_email` with `[REF]` in the subject and a Message-ID; recorded with the requests it asked about; a note in the chat. Needs real SMTP (`MAIL_MAILER`; it is `log` in dev: the panel warns).
- **Reply:** `POST /mail/inbound` (the mail service's inbound webhook; fields `from, subject, text, in_reply_to, attachments[]`; header `X-Inbound-Secret` = `PORTAL_MAIL_INBOUND_SECRET`, off when empty). Matched by Message-ID or `[REF]`, and acted on only from the client's own address (else `unmatched`). The AI reads it (attached / will send later / does not apply / question); PHP puts the text in the chat, the attachments into the open requests (the document reviewer then files them), notes «will send later / not applicable / question» on the request WITHOUT changing its status, and flags `needs_accountant`. Without the AI the reply still reaches the chat. The office can also paste a reply by hand (a forwarded email, a call note).
- **Reminders:** `php artisan portal:follow-up` (scheduled daily 09:00) re-sends an unanswered email after `PORTAL_MAIL_REMIND_AFTER_DAYS` (3), up to `PORTAL_MAIL_MAX_REMINDERS` (3), only with `PORTAL_MAIL_AUTO_REMIND=true`.
- Reading a mailbox directly (IMAP) is not built: it needs the IMAP extension or a library; use an inbound-email service that posts to the webhook, `PORTAL_MAIL_REPLY_TO` being the address it watches.

**The accountant's own mailbox (2026-11-18):** `/account/mail` («بريدي الإلكتروني», `clients.manage`, linked from the account page and from the follow-up panel). The accountant picks Gmail / Outlook / Yahoo / Zoho / SMTP (`config/mail_providers.php` fills the server, port and where to make the app password), gives their address and an **app password**; saving sends a test message to themselves (`MailSender::test`) and a refusal is explained in words (wrong app password, unreachable server, TLS). Table `mail_accounts`, one per user, password encrypted by the model cast and never shown again (empty = keep; a new server/port/username needs it typed again). Follow-up emails (`FollowUp::send`) go from the sender's mailbox with Reply-To = their address, so replies land in the inbox they already read (paste them into the panel, or use the inbound webhook); a reminder uses the mailbox of whoever sent the first email. With no mailbox of their own a user sends from the system mailbox only if `MAIL_MAILER` is not `log`; else the send is refused and the panel links to the setup page.

**Replies are read from the mailbox (2026-11-18):** `ReplyFetcher` (command `portal:fetch-replies`, every two minutes; button «اقرأ الردود الآن» on `/account/mail`) reads the accountant's inbox over IMAP with the same address and app password (`ImapMailbox`: TLS socket, no PHP extension; `EXAMINE`, so nothing in the mailbox is ever changed). `MimeParser` reads the raw message (multipart, base64/quoted-printable, windows-1256, RFC 2047/2231 names). A message is taken only when it answers one of OUR emails (Message-ID in In-Reply-To/References, or `[REF]` in the subject) from the client's own address; it then goes through `FollowUp::receive` (AI reads it, attachments filed in the requests, chat told). Last UID is kept (`mail_accounts.imap_last_uid`), duplicates are skipped by Message-ID; the first read looks only at mail since the day before the accountant's first email. IMAP host per provider in `config/mail_providers.php`; IMAP must be on in the mailbox (Gmail: Settings → Forwarding and POP/IMAP). The scheduler (`schedule:run` every minute) must run for this to be automatic.

## Audit findings (ملاحظات المراجعة) — step 11

The client's documents are read, checked and matched with the books; the findings are gathered for the accountant.

- **Documents ↔ trial balance** (`App\Services\Audit\DocumentMatch`). When the AI reviews an upload (`DocumentReviewer`, version 2) it also copies every balance the document states (`balances`: kind bank / cash / customer / supplier / loan / related_party / zakat / vat / gosi / inventory / other, the reference printed, the counterparty, the date, the amount). PHP finds the account of the year's trial balance (`TrialBalanceBook`: the run of the year's statements, else the client's latest) among the accounts of the kind's classes (`config/tb_matching.php`), by the reference's digits, else the counterparty's name, else — for a bank, cash, loan… — the only account of the class. Status: `matched` (under 2 riyals), `differs`, `other_date`, `not_found`, `no_tb`; kept on `client_files.review.tb`. It is never sent to the client: a difference is the accountant's finding, not the document's fault.
- **Recalculations ↔ trial balance.** The books' figure of a recalculation is the trial balance's own (its accounts by classification; `sub_only` for prepaid and the allowance), no longer the AI's copy (that only where no account is classified, with a note). `analysis.computed_vs_tb` is the recalculation minus the trial balance.
- **Findings** (`App\Services\Audit\Findings`): recomputed on every view from the reviews and the prepared papers — balance differences, documents still with problems, recalculations against the trial balance (with the suggested adjusting entry from `tb_matching.papers.*.more/less`), payroll differences, missing data, working-paper differences and open rows. The accountant's word (`open | adjusted | accepted | dismissed` + comment) is kept by the finding's key in `audit_findings`.
- Pages: `/work/findings`, `/clients/{id}/findings` (+ export to Excel). API: `GET /api/v1/clients/{id}/findings`, `PUT /api/v1/clients/{id}/findings/{key}`, `GET /api/v1/clients/{id}/findings/export`.


## Materiality (الأهمية النسبية) — step 12, and the revenue sample (عينات الإيرادات) — step 13 (2026-11-21)

- **Materiality** (`App\Services\Audit\Materiality`, ISA 320). From the client's financial statements of the year (the report whose period ends in it, the one worked on last): each benchmark (profit before zakat 5–10%, revenue 0.5–1%, total assets 1–2%, equity 1–5%, total expenses 0.5–2%; `config/audit.php`) with its amount and range. Proposed: the profit before zakat when it is at least 3% of the revenue (a steady profit), else the revenue, else the total assets. The accountant chooses the benchmark, the percentage, the risk (performance materiality 75 / 60 / 50% of the overall, or a percentage typed) and the clearly trivial threshold (5%), with a reason. The overall materiality is rounded down (to the thousand from 10,000). The page lists the statement lines at or above the performance materiality (significant, × how many times).
- **Revenue sample** (`App\Services\Audit\RevenueSampling`, ISA 530). The population is the client's sales list (`SalesListReader`): a sales account statement (credits = sales, debits = returns) or a list of invoices (the amount before VAT where printed), from Excel (the header row found by its words, `audit.sampling.columns`; totals and balances brought forward left out) or a PDF (copied row by row by the AI, kind `sales-list-1`, cached like the other PDF readings; the AI budget applies). It is uploaded, or picked from the client's own uploads (purpose `sales`). The list is reconciled with the revenue in the statements (agrees within the clearly trivial threshold, else a warning). The sample: every sale at or above the performance materiality (key items), then a systematic monetary-unit sample of the rest: size = the rest's total × the assurance factor (high 3.0 / moderate 2.3 / low 1.6) ÷ the performance materiality, at least 10; the random start is kept (`seed`), so the same sample comes again. The page says when the performance materiality changed after the sample was drawn. Exported as a working paper (Excel, right to left): the materiality, the population and its reconciliation, how it was drawn, the items with the tests' columns (invoice, delivery, collection, period, VAT, notes) and the conclusion.
- **A file of every account's statement** (كشوفات حساب الحسابات: a block per account under «: الحساب»): only the sales accounts are the population (`SalesListReader::salesRole`: names of sales or revenue, not costs, staff, VAT or other income; with a chart numbered by class, the revenue class 4 only), their credits sales and debits returns, the sales returns accounts' debits returns; the page lists the accounts taken. A row is judged by all its words (opening balances, an account's total «اجمالي الحساب», the amount in words «فقط … لا غير» are never items). The page warns when the file's dates fall outside the audited year.
- **Downloads** (`public/js/busy.js`): the file fetched is saved through a `blob:` link that the download handler never takes for another download (it used to fetch it again for ever).
- Table `audit_plans` (company, year: `materiality` = the accountant's choice, `sales` = the list read, `sampling` = the sample drawn). Pages: `/work/materiality`, `/work/sampling`, `/clients/{id}/materiality`, `/clients/{id}/sampling` (+ `sampling/sales`, `sampling/draw`, `sampling/export`). Tests: `AuditPlanTest`, `AuditPlanningAndNotesTest`.


### As the firm's working papers 2003 and 7002 (2026-11-22)

The user brought how 1audit's working papers do it; steps 12 and 13 now follow them.

- **Materiality (2003), four steps** (`Materiality::build`): 1. the measures this year and last (total assets, gross profit, profit before zakat and tax, net profit, revenue, total liabilities, equity: the statements' lines and their comparatives); 2. a percentage on each basis (`config audit.materiality.bases`: total assets 1%, revenue 1%, profit before zakat 10% ticked by default; the others offered), its materiality this year and last, then the rows «الأعلى» and «المتوسط» of the bases ticked (a nil or negative basis, a loss, gives none and is left out); 3. the preliminary materiality: one basis, the highest or the average (proposed: the profit when steady, else the revenue), rounding down optional; 4. performance materiality 50% and clearly trivial 5% of it, with the justification. Saved: `percents`, `bases`, `choice`, `performance_percent`, `trivial_percent`, `round`, `reason`. The samples page shows it locked at the top.
- **Revenue samples (7002)** (`RevenueSampling`): several samples a year (`sampling.samples[]`, a sample saved before as the first), each on one account of the sales list (sales; other revenue — «إيرادات أخرى» — is a population of its own; or the whole list), by a method: `mus` (statistical, monetary unit) or `strata_amount` (strata of equal value, 2–10) / `strata_date` (by month), both non-statistical, the size shared out by the strata's value (one at least each, what a stratum can't take given to the others) and picked at random in each from the kept seed. The table: the account, its population, the sample size, the misstatement found, the misstatement projected, the result. For each entry the accountant gives the audited amount (and a note): misstatement = book − audited; key items count as found; projected: MUS by tainting × interval, strata by each stratum's misstatement rate × its value. Result: pending, partial, acceptable (≤ clearly trivial), above_trivial (to accumulate), material (≥ performance materiality). Routes `sampling/draw` (account, method, strata, assurance), `sampling/{sample}/results`, `sampling/{sample}/delete`, `sampling/export?sample=`. The working paper exports the entries with their audited amounts and a formula for the misstatement, the tests' columns, found, projected and the conclusion.
- Not done from 1audit's: the control tests («اختبار رقابي») and the documents a control test covered taken out of the detail test's population.
- **The office's limits on every sample** (the user's rule, 2026-11-22; `audit.sampling.limits`, `RevenueSampling::limits`): the whole sample, key items included, holds 12% to 25% of the population's invoices, and whatever the share never more than 50 nor fewer than 5 (all of them when there are fewer). The method's size is brought inside them; more key items than 50: the largest 50; fewer strata to fill than there are: one each in the strata of the most value; a monetary-unit sample short of the minimum is made up at random (`top_up`). The page says what the method asked for and the limits.
- **The measures' source** (2026-11-22, `materiality.source`): `statements` (the year's financial statements and their comparatives, the default) or `trial_balance` (`Materiality::run`: the run of the year's statements, else the client's latest classified one, built as it is with nothing of the report's: no entries, no zakat charge; last year's balance sheet from its opening columns, last year's income «—»). Usable before the statements are prepared. A toggle at the top of the page (`?source=`), saved with the form.
- **A sample on any account** (2026-11-22, the user's request: «زي وان اوديت»; the page is «العينات»): the new sample's account is any account of the year's trial balance (`RevenueSampling::trialBalanceAccounts`: by main class, its natural side from the taxonomy, else its balance; the year's movement on that side and its balance). Its population: its entries on that side in the accounts' statements file (every account is now kept with its debit and credit, `SalesListReader`; `ledgerPopulation` by number, else name), or in its own statement uploaded with the sample (`statement`). Each sample keeps its selected entries (`selected[].row`) and the trial balance's figure (`tb`), shown against the population; a new statements file keeps them. The revenue reconciliation stays for the revenue accounts of the file.

### 14. Audit procedures (the audit program)

- **What it is** (`App\Services\Audit\AuditProcedures`, `config/audit_procedures.php`, page `/work/procedures` · `/clients/{id}/procedures`): the procedures tab of each working paper, as in the firm's audit software. There are 19 areas: 1000 acceptance, 2000 planning, 3000 risk, 5100–5700 assets, 6100–6500 liabilities and equity, 7002 revenue, 7100 cost of revenue, 7200 expenses and 8000 completion. The areas hold 133 procedures, each with:
  - its assertions (existence, occurrence, completeness, accuracy, valuation, rights, cut-off, classification, presentation);
  - its type (general, analytical, control, detail, or sample, which links to step 13).
- **What the accountant records on each procedure:**
  - a status: pending, done, exception or not applicable;
  - a reference (the paper or sample number);
  - a note, kept with who answered it and when.
  The accountant can also add procedures of their own (`c1`, `c2`, …) and delete them later. The program's own procedures can't be deleted; they are marked not applicable instead.
- **Per area:**
  - The balance comes from the statement lines listed under `lines`, through `Materiality`'s `lines`. The area is «significant» when the balance is at or above the performance materiality.
  - A whole area can be marked not applicable, with a reason.
  - The accountant writes the area's conclusion.
- **Sign-off:**
  - The preparer signs only when no procedure is left pending.
  - The reviewer signs after the preparer.
  - Any change to a signed area drops both sign-offs.
- **Where it is kept:** `audit_plans.procedures`. The step is done when every area is signed by its preparer or not applicable.
- **Export:** `procedures/export` (optionally `?area=`) gives an Excel file with a summary sheet plus one sheet per area.
- **Rules for editing the program:** add new procedures only at the end of an area, and never renumber one, because the answers are kept under each procedure's key.
- **Tests:** `AuditProceduresTest`.
- **Linked to the requirements (step 8):** each area names what it rests on.
  - `requirements`: sections of `config/audit_requirements.php`. A rule can also be «section::word», which takes only that section's requests whose title holds the word.
  - `papers`: the working papers and recalculations the client fills (the request's `paper` key, e.g. `bank-confirmations` or `recalc-eosb`).
  - `standards`: the ISAs the area applies.
  - `framework`: the IFRS for SMEs sections of the balances it audits.

  What the page does with this:
  - The area shows the client's requests of that year with their status (each links to `#req-{id}`).
  - Each procedure can take one of those requests as its evidence (`items.{code}.request`). A request from another area is dropped. A procedure marked done whose evidence is not yet accepted gets a warning.
  - The preparer can't sign while a required (non-optional) request is pending, sent back, or uploaded and not yet accepted (`AuditProcedures::AWAITED`; error `requirements_awaited`).
  - On the requirements page, each request shows the areas it serves (`AuditProcedures::areasOf`), linking back to them.
  - The export adds an evidence column, the standards, and the area's requirements.

## The engagement file (ملف الارتباط, 2026-11-23)

The office's order of the work, as six phases (config/engagement.php): **acceptance** (1 client, details, permanent file) ·
**data intake** (2 trial balances, 3 opening balances and prior statements, 4 classification) · **planning** (5 entity and risks,
6 materiality, 7 audit plan) · **fieldwork** (8 requirements, working papers, recalculations; 9 samples; 10 findings, adjusting
entries and misstatements) · **completion** (11 zakat and tax — after the entries, 12 final statements, 13 completion memo) ·
**reporting** (14 partner review and release). The side menu and the chips follow it.

- **Status and blockers are the server's** (App\Services\Engagement\Engagement): each step's status (not_started, in_progress,
  waiting_client, ready_for_review, approved), its sign-offs, whether it is locked, the blockers (code, message ar/en, link), the
  current phase and the next step. `GET /api/v1/engagements/{client}/status?year=` (also `/clients/{client}/engagement`, and the web
  `/clients/{client}/engagement/status`). A step whose `requires` isn't done refuses its page (shows its blockers); `after` is a note.
  `ENGAGEMENT_LOCKS=false` turns the locks off (the older tests do).
- **Sign-offs** (`engagement_signoffs`): prepared, reviewed, approved (the partner, on the release), eqr. Each keeps the step's
  content hash: a change voids it. The same person can't prepare and review. An open review note blocks the reviewer's sign-off,
  the partner's approval and the release.
- **Review notes** (`review_notes`): raised on a step, answered by the preparer, closed by whoever raised them.
- **Materiality versions** (`materiality_versions`): the paper is a draft; approving keeps a version that never changes (the
  justification required; the highest/average never approved; a later version says why it changed). Samples, the plan's
  significance and the misstatements use the version in force; a sample of an older version is flagged for reassessment.
- **Risk register** (`audit_risks`, step 5): suggested from the figures (ISA 240 revenue and override, a loss or negative equity,
  related parties, estimates at or above PM); likelihood × magnitude gives the rating; a significant risk needs a detail/sample
  procedure of its area linked or the plan is blocked; the highest rating on revenue gives the sample's default factor.
- **Samples (the brief's §4)**: key items (≥ PM) all tested, outside the cap; n = remainder × CF ÷ (PM − expected × expansion);
  the office's limits hold n only; above the cap a decision (full / lower_assurance / capped_with_approval) with a justification;
  achieved CF = executed n × PM ÷ remainder, shown always («high» only at 3 or more). No sample without an approved materiality;
  a ledger mostly outside the year is refused without a written reason.
- **Adjusting entries** (`adjusting_entries`, `adjusting_entry_lines`, step 10): balanced or not saved; proposed → accepted →
  posted (or rejected → a misstatement). ReportSource::result adds the posted ones to the run (the adjusted trial balance), so the
  statements and zakat change and the report is flagged stale; unposting gives them back. Import from Excel/CSV (match by number,
  then name; an unbalanced entry or unknown account listed with why, not saved). PDF import isn't built yet.
- **Misstatements** (`misstatements`, ISA 450): typed, refused entries, and each sample's found and projected misstatement. Below
  trivial listed, not counted. The uncorrected total (absolute amounts) above overall materiality blocks an unmodified opinion.
- **Completion memo** (step 13) and **release** (step 14) on `audit_plans.completion` / `.release`: the opinion must agree with the
  misstatements and the going-concern conclusion; issued only after the partner's approval, kept with the run's fingerprint.
- **audit_logs**: who, when, before and after, for every change on these registers and sign-offs.

## What the full-cycle example corrected (2026-12-21)

`php artisan demo:full-cycle` (docs/08) took a made-up client through every step. These are the rules it changed.

**Documents against the trial balance** (`DocumentMatch`, `Findings::documents`)
- A balance the AI read as `other` is given its kind again from the label (`config/tb_matching.php`, each kind's `pattern`).
- A balance whose kind has no usual side, and whose document doesn't state a side, takes the side of the account's own
  balance.
- **Matching by amount.** If the name doesn't find the account, a single account holding the same amount does (`by: amount`).
  - For a kind, this applies only when the document has one balance of that kind, on the kind's side when it has one.
  - For `other`, the label must share a word with the account's name.
- **Matching by total.** A list of parties under one control account is compared as one total (`by: total`, with
  `parties`). This applies when none of the list's balances matched on its own and there are at least two. It covers
  customers, suppliers, and the partners' shares under capital (the new kind `capital`).
- **Re-matching.** A document read before the trial balance was uploaded is matched again against the current trial
  balance when the findings are read (from `review.read.balances`).

**The trial balance's figures for the papers**
- `TrialBalanceBook` leaves the income statement's accounts out of a balance-sheet figure.
- The depreciation paper is compared with net book value 139,600. It used to be 198,500, because the expense and the
  disposal gain were counted in.
- A paper with no trial balance figure (`tb_matching.papers.<key> = null`, payroll) is not compared.

**Recalculations**
- An asset sold within the year keeps its row: its cost goes in disposals, and the depreciation written back is the
  opening accumulated depreciation.
- When disposals reach cost plus additions, the net book value is nil.

**Sampling**
- A general journal with an account column on each line is read account by account (`SalesListReader`).
- This lets the receivables' main account be sampled from its movements.

**Zakat**
- `GET …/zakat-tax` shows the year's provisions as formed and used (`provisions`), taken from the provisions' schedules.
- The provisions formed are added to the adjusted profit by themselves while the accountant gives no `profit_additions`
  (2026-12-21), and `provisions_added` says so. A typed 0 adds nothing and warns `provisions_not_adjusted`.
- What was used of them is not deducted by itself: `provisions_used` gives the amount to enter in `profit_deductions`.
- The zakat step and the zakat note stand on the same answers (`ZakatCalculator::answers`).
- With Saudi and foreign partners together, the zakat note says the share the zakat is on (template block `zakat_share`).

**Signing off the file**
- **The requirements step** is complete when every request is accepted or not applicable. It never could be before: a
  bool was compared with an int.
- **Statements and zakat.** A refused signature says `report_blocked` and gives the report's reasons.
- **The statements' sign-off** rests on what the statements are made of: the report's own content (without its status,
  dates and the AI's review) and the posted entries. Making the final version no longer voids it.
- **Closing the file**
  - The closure checklist has `final_version`: the file isn't closed before a final version of the statements exists.
  - The archive step is signed after the closure: it is the review of the closed file. Every other change stays
    refused (423 `FILE_CLOSED`).

**API**
- `PUT office/trial-requests/{id}` answers 404 for an unknown request.
- `POST office/cpd` and `POST office/declarations` answer 201.
- The assistant's driver is resolved per call.
- The documented statuses of time, fee, tax checks, exceptions, the procedures' profile, recalculations, the office's
  procedures, CPD, declarations, profitability, the assistant and trial requests are checked (`tests/Support/PracticeApiContract.php`).
- A `can:` refusal is documented as `PermissionDenied`.

**The review of an upload** (`DocumentReviewer`, version 3): a document that answers the request it was uploaded to, even in part, keeps it. Before, one
file with the bank statements and their reconciliation could be moved to the reconciliations' request, leaving the statements' pending.
