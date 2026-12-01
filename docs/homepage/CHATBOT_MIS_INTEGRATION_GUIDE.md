# AI Chatbot & MIS Integration — Technical Architecture & Implementation Guide

**System:** NIELIT Bhubaneswar Campus Portal & MIS  
**Assistant:** Gyansetu / Vani (AI Campus & Portal Guide)  
**Languages Supported:** English, Hindi (हिन्दी), Odia (ଓଡ଼ିଆ)  
**Prepared for:** NIELIT Management & MIS Engineering Team  

---

## 1. Executive Overview

The NIELIT Bhubaneswar AI Chatbot is integrated directly with the live **MySQL-backed Management Information System (MIS)** using native PHP APIs—no third-party middleware is required. Rather than acting as a static FAQ widget, the chatbot queries real-time course and batch availability, performs role-aware student/staff lookups, writes validated student registrations directly into MIS tables, generates official Admission Form PDFs, and exposes authenticated REST endpoints for external MIS synchronization.

---

## 2. AI Models & Backend Engines Used

The assistant uses a **multi-tier hybrid architecture** (`ai_provider = 'auto'` by default in `portal_assistant_load_config()`), configured via **Master Admin → System Settings → API & Automation** (`portal_automation_settings` table) or local config (`config/portal_assistant.local.php`).

| Priority | Engine / Model | Default Model | Purpose | File Reference |
|---|---|---|---|---|
| **1** | **Google Gemini** *(Primary AI)* | `gemini-2.5-flash` | Natural-language understanding, multilingual replies, and **Function Calling** (`temperature: 0.35`, `maxOutputTokens: 700`, up to 3 tool hops) | `includes/portal_assistant_helper.php` (`saarthi_gemini_reply`) |
| **2** | **OpenAI** *(Optional Backup AI)* | `gpt-4o-mini` | Backup LLM with live tool calling if Gemini is unavailable | `includes/portal_assistant_helper.php` (`portal_assistant_openai_reply`) |
| **3** | **Local Multilingual State Machine** *(Always-On Fallback)* | Rule-based + Regex/NLP | Deterministic 5-step registration, live DB course search, roadmaps, and zero-API-key fallback in EN/HI/OR | `includes/portal_assistant_helper.php` (`saarthi_local_reply_structured`, `saarthi_handle_registration_flow`) |

---

## 3. How a User Query Gets Answered (Step-by-Step Pipeline)

Every message sent from the chat widget hits `POST /api/portal_assistant_chat.php`, which calls `portal_assistant_chat()` in `includes/portal_assistant_helper.php`.

```mermaid
flowchart TD
    A["User sends message in Widget (EN / HI / OR)"] --> B["POST /api/portal_assistant_chat.php"]
    B --> C{"Session Rate Limit OK?<br/>(60 req/hr)"}
    C -- No --> C1["HTTP 429 Too Many Requests"]
    C -- Yes --> D["Detect Language (EN / HI / OR)<br/>& Load Site + Actor Context"]
    D --> E{"Contains Sensitive Input?<br/>(Password / OTP / PIN / Card)"}
    E -- Yes --> E1["Safety Guard: Refuse & Return Helpdesk Info"]
    E -- No --> F{"Active 5-Step Registration<br/>in PHP Session?"}
    F -- Yes --> F1["Local Registration State Machine<br/>(Extract, Validate, Save to MySQL on Confirm)"]
    F -- No --> G{"Authenticated Student / Admin<br/>MIS Action Match?"}
    G -- Yes --> G1["portal_assistant_try_actions()<br/>(Own Profile or Staff Email/ID Lookup)"]
    G -- No --> H["AI Provider Cascade (auto)"]
    H --> H1["1. Google Gemini (gemini-2.5-flash) + Function Calling"]
    H1 -- "Tool Call?" --> T["Execute MIS Tool in MySQL<br/>(search_courses / register_student / roadmap / callback)"]
    T --> H1
    H1 -- null --> H2["2. OpenAI gpt-4o-mini (if configured)"]
    H2 -- null --> H3["3. Local EN/HI/OR Fallback Engine"]
    H1 -- Reply --> R["JSON Response + Quick Replies + UI Cards"]
    H3 --> R
```

### Detailed Query Resolution Stages

1. **Rate Limiting & Sanitization (`api/portal_assistant_chat.php`):**
   - Enforces `60` messages per PHP session per hour (`portal_assistant_rate_limit_ok()`).
   - Caps message length at `2,000` characters.
2. **Language Auto-Detection (`saarthi_detect_language()`):**
   - Recognizes Devanagari (`हिन्दी`), Odia (`ଓଡ଼ିଆ`), Romanized switch commands (`"Hindi mein batao"`, `"Odia re kuha"`, `"Switch to English"`), or UI language pill selection.
3. **Sensitive Data Guard (`saarthi_has_sensitive_payment_input()`):**
   - Blocks passwords, OTPs, UPI PINs, and card numbers before any external LLM is called.
4. **Stateful 5-Step Registration Engine (`saarthi_handle_registration_flow()`):**
   - Runs locally for speed, deterministic validation, and zero API cost per form field:
     - **Step 1:** Course & Campus selection
     - **Step 2:** Full Name, 10-digit Mobile, Email
     - **Step 3a & 3b:** DOB, Gender, Father's & Mother's Name, Religion, Marital Status, Birth Mark
     - **Step 4:** Multi-exam Academic History (`10th`, `12th`, `B.Tech`, etc., board/university, passing year, stream, %/CGPA)
     - **Step 5:** Category, PwD Status, Aadhar/APAAR ID, Address → **Summary Card** → **Confirm** → saves to MySQL + triggers Admission PDF & document upload.
5. **Authenticated MIS Actions (`includes/portal_assistant_actions.php`):**
   - **Logged-in Student (`$_SESSION['student_id']`):** Can ask *"check my student details"* to view their enrollments (`getEnrollmentsForStudentId()`) and record status.
   - **Logged-in Admin/Staff (`$_SESSION['admin']`):** Can look up records directly by email, `NIELIT/...` Student ID, or request a `"student update report"`.
6. **LLM Function Calling (Gemini / OpenAI):**
   - When Gemini (`gemini-2.5-flash`) is called, it receives the system prompt (`saarthi_system_prompt()`) plus **4 live MIS tool declarations**:
     - `search_courses(keyword, location, status)`
     - `get_site_roadmap(lang)`
     - `register_student(...)` *(only allowed after explicit user confirmation)*
     - `log_support_callback(name, phone, email, issue, category)`
   - Gemini outputs a `functionCall` → PHP executes the MySQL query in `saarthi_execute_tool()` → returns real DB JSON to Gemini → Gemini formats the final answer in the user's language.

---

## 4. MIS Database Integration Map

The chatbot connects directly to the portal's MySQL database (`$conn` from `config/config.php`) via `includes/portal_assistant_tools.php`:

| MIS Operation | Function | MySQL Tables Accessed | Access Type |
|---|---|---|---|
| **Live Course & Seat Search** | `saarthi_search_courses()` | `courses`, `centres`, `batches` | `SELECT` |
| **Student Registration** | `saarthi_register_student()` | `students`, `student_accounts`, `student_enrollments`, `education_details` | `INSERT` / `UPDATE` |
| **Student / Staff Lookup** | `portal_assistant_actions.php` | `students`, `student_accounts`, `student_enrollments` | `SELECT` (Session-gated) |
| **Helpdesk Callback Ticket** | `saarthi_log_support_callback()` | `support_tickets` | `INSERT` |
| **AI & Portal Settings** | `getPortalAutomationSettings()` | `portal_automation_settings` | `SELECT` / `UPDATE` |
| **Audit / Activity Sync** | `activity_logger.php` | Activity feed table | `INSERT` / `SELECT` |

---

## 5. How to Integrate Chatbot with an External or Central MIS

If you need to connect this chatbot to another MIS system (e.g., Central NIELIT MIS, an external ERP, or a reporting portal), there are **three direct integration patterns**:

### Pattern A: Inbound REST API (External MIS → Portal)
- **Endpoint:** `GET /api/v1/activity_feed.php?since_id=0&limit=50&source=student_record_inspector`
- **Authentication:** Pass `X-API-Key: <key>` header (validated against `api_keys` table or `NIELIT_API_MASTER_KEY` / `config/api.local.php` in `api/config/api_config.php`).
- **Use Case:** External MIS polls incremental student registrations, document uploads, and updates using `next_since_id`.

### Pattern B: Direct Webhook Push (Portal → External MIS)
- **Configuration:** Enable in **Admin → System Settings → API & Automation** (`webhook_enabled`, `webhook_url`, `webhook_secret`).
- **Use Case:** Whenever a student registers via the chatbot (`saarthi_register_student()`), the portal pushes a signed JSON payload directly to the external MIS webhook endpoint in real time.

### Pattern C: Custom Tool Adapter (Chatbot → External MIS API)
- To let the chatbot query or push directly into a separate MIS database/API:
  1. Add a helper function in `includes/portal_assistant_tools.php` (e.g., `mis_fetch_student_status()` calling the external MIS REST API with `curl` + bearer/API key).
  2. Register its JSON schema in `saarthi_gemini_reply()` (`functionDeclarations`) and `portal_assistant_openai_reply()` (`tools`).
  3. Dispatch it inside `saarthi_execute_tool()` and enforce session/OTP verification before returning any personal student data.

---

## 6. Security & Governance Controls

- **Zero Credential Exposure:** API keys (`gemini_api_key`, `openai_api_key`, `master_key`) are stored in git-ignored local config (`config/portal_assistant.local.php`, `config/api.local.php`) or hidden DB settings—never committed to Git.
- **Role-Based Access Control (RBAC):** Student and admin lookup actions in `portal_assistant_actions.php` strictly verify active PHP sessions (`$_SESSION['student_id']` / `$_SESSION['admin']`).
- **Scoped PDF Download Tokens:** Admission PDFs (`api/saarthi_admission_pdf.php`) require a session-bound HMAC token (`saarthi_issue_pdf_token()`) valid for 1 hour.
- **Prepared Statements & Input Validation:** All MySQL reads/writes use `mysqli` prepared statements (`bind_param`), strict phone/email/date/exam validation, and session rate limiting (`60` requests/hour).

---

## 7. Key Files Reference

- **Widget UI:** `includes/portal_assistant_widget.php`, `assets/js/portal_assistant.js`, `assets/css/portal-assistant.css`
- **Chat API:** `api/portal_assistant_chat.php`
- **Core Orchestrator & LLM Calls:** `includes/portal_assistant_helper.php`
- **MIS Database Tools:** `includes/portal_assistant_tools.php`
- **Authenticated MIS Actions:** `includes/portal_assistant_actions.php`
- **Admission PDF & Document Upload:** `api/saarthi_admission_pdf.php`, `api/saarthi_upload_documents.php`
- **External MIS Activity Feed & Auth:** `api/v1/activity_feed.php`, `api/config/api_config.php`
