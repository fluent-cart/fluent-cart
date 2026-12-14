# Workflow: PDF & Email Attachments

Read this when working on PDF generation, email attachments, PDF templates, E-Invoice/ZUGFeRD, or seller details.

## Key Files

- `app/Services/PDF/OrderReceiptPdfService.php` — Main PDF generation orchestrator
- `app/Services/PDF/PdfGeneratorService.php` — mPDF configuration and HTML preparation
- `app/Services/PDF/ReceiptPdfTemplateService.php` — Template CRUD and storage
- `app/Services/PDF/DefaultPdfStructures.php` — Default Gutenberg block structures for each template
- `app/Services/PDF/SellerDetailsService.php` — ZUGFeRD seller details storage
- `app/Services/Email/EmailNotificationMailer.php` — Email sending with PDF attachment logic
- `app/Services/Email/EmailNotifications.php` — 21 notification type definitions
- `app/Services/Email/Mailer.php` — WordPress wp_mail() wrapper with attachments
- `app/Services/Invoice/ZugferdXmlGenerator.php` — ZUGFeRD XML facade
- `app/Services/Invoice/En16931ExportService.php` — EN16931 XML pipeline
- `app/Services/Invoice/Domain/` — Invoice DTOs (En16931Invoice, InvoiceLine, Seller, Customer, Money)
- `app/Http/Controllers/PdfTemplateController.php` — REST API for templates and seller details
- `app/Hooks/Handlers/BlockEditors/PdfBlocks/` — Gutenberg PDF block server-side renderers
- `app/Services/ShortCodeParser/ShortcodeTemplateBuilder.php` — Smartcode replacement in templates
- `resources/admin/Modules/Settings/PdfTemplate/` — Vue admin UI (index, edit, settings, routes)

## PDF Generation Pipeline

`OrderReceiptPdfService::generateReceiptPdf(Order $order, string $templateId)`

```
1. Validate Fluent PDF plugin active & fonts installed
2. Load PDF structure from ReceiptPdfTemplateService::getPdfStructure($templateId)
3. Load order relations (customer, items, addresses, transactions, tax rates)
4. Parse Gutenberg blocks → HTML
   - fluent-cart/* blocks: render_block() for server-side rendering
   - Static blocks: extract innerHTML directly
5. Replace smartcodes via ShortcodeTemplateBuilder::make($html, $data)
6. Wrap in HTML document with default styles
7. Inline CSS with Emogrifier
8. Strip z-index/position for PDF/A compatibility
9. Generate ZUGFeRD XML if enabled (via ZugferdXmlGenerator)
10. Configure mPDF (font, paper size, orientation)
11. Embed ZUGFeRD XML as PDF/A-3 associated file (if no watermark)
12. Apply watermark if configured
13. WriteHTML → Output to temp file → return path
```

## Email Attachment Flow

```
Order Event (e.g. OrderPaid)
  → Listener dispatches async action
    → fluent_cart/order_paid_done hook
      → EmailNotificationMailer::mailEmailsOfEvent()
        1. Get notification config for event
        2. Check attach_pdf_template setting
        3. If set → OrderReceiptPdfService::generateReceiptPdf()
        4. Mailer::addAttachment($pdfPath)
        5. Mailer::send() → wp_mail() with attachments
        6. Cleanup: unlink temp PDF file
```

### Supported Email Events (registered in actions.php lines 18-88)

| Hook | Event |
|------|-------|
| `fluent_cart/order_placed_offline` | Offline/pending order placed |
| `fluent_cart/order_paid` | Order payment received |
| `fluent_cart/order_paid_done` | Order paid (async, after processing) |
| `fluent_cart/order_refunded` | Order refunded |
| `fluent_cart/subscription_renewed` | Subscription renewal |
| `fluent_cart/subscription_canceled` | Subscription canceled |
| `fluent_cart/shipping_status_changed_to_shipped` | Order shipped |
| `fluent_cart/shipping_status_changed_to_delivered` | Order delivered |
| `fluent_cart/invoice_reminder_overdue` | Overdue invoice reminder |
| `fluent_cart/subscription_renewal_reminder` | Renewal reminder |
| `fluent_cart/subscription_trial_end_reminder` | Trial ending reminder |

### Backward Compatibility

Old `attach_pdf: 'yes'` setting auto-maps to `attach_pdf_template: 'order_receipt'` (EmailNotificationMailer line 173-176, EmailNotifications line 41-45).

## PDF Templates

### Built-in Templates (ReceiptPdfTemplateService)

| ID | Title | Use Case |
|----|-------|----------|
| `order_receipt` | Order Receipt | Paid order confirmations |
| `renewal_receipt` | Renewal Receipt | Subscription renewals |
| `refund_notice` | Refund Notice | Refund confirmations |
| `proforma_invoice` | Proforma Invoice | Offline/pending orders |

### Template Structure

Stored in `fct_meta` option key `receipt_pdf_templates`:

```php
[
    'name' => 'order_receipt',
    'title' => 'Order Receipt',
    'is_default' => true,
    'pdf_settings' => [
        [
            'active' => 'yes',
            'pdf_structure' => [
                'content' => '<!-- Serialized Gutenberg blocks -->',
                'meta' => [
                    '_fluent_cart_paper_size' => 'A4',        // A4, Letter, Legal
                    '_fluent_cart_orientation' => 'Portrait', // Portrait, Landscape
                    '_fluent_cart_font' => 'DejaVuSans',
                    '_fluent_cart_watermark_enabled' => 0,
                    '_fluent_cart_watermark_text' => 'PAID',
                ]
            ]
        ]
    ]
]
```

### Custom Templates

Created via `ReceiptPdfTemplateService::createTemplate($title)`. Generates slug from title. Custom templates can be deleted; built-in ones cannot.

### PDF Gutenberg Blocks

Server-side rendered blocks in `app/Hooks/Handlers/BlockEditors/PdfBlocks/`:

- `fluent-cart/receipt-header` — Logo + title header
- `fluent-cart/receipt-item-table` — Order line items table
- `fluent-cart/receipt-payment-summary` — Subtotal, tax, shipping, total
- `fluent-cart/receipt-meta` — Order number, date, payment method, status

## E-Invoice / ZUGFeRD

### Configuration

Seller details stored in `fct_meta` key `seller_details` (SellerDetailsService):

```php
[
    'zugferd_enabled' => '0',           // '1' to enable
    'zugferd_profile' => 'en16931',     // en16931 | xrechnung | zugferd_extended
    'seller_vat_id' => '',              // Required when enabled (or legal_registration_id)
    'seller_tax_id' => '',
    'seller_legal_name' => '',
    'seller_legal_registration_id' => '', // Required when enabled (or vat_id)
    'seller_legal_registration_scheme' => '',
    'seller_contact_name' => '',
    'seller_contact_email' => '',
    'seller_contact_phone' => '',
    'seller_bank_iban' => '',
    'seller_bank_bic' => '',
    'seller_bank_account_name' => '',
    'seller_electronic_address' => '',
]
```

### XML Generation Pipeline

```
ZugferdXmlGenerator::generate(Order $order)
  → En16931ExportService::generateXml($order, $profile)
    1. En16931InvoiceMapper: Order → En16931Invoice DTO
    2. InvoiceCalculationEngine: Calculate line/document totals
    3. Profile::validate(): Validate against profile rules (BR-* business rules)
    4. Profile::serialize(): Generate CII XML via CiiSerializer
```

### Domain DTOs (app/Services/Invoice/Domain/)

- `En16931Invoice` — Top-level invoice with seller, buyer, lines, totals
- `InvoiceLine` — Line item with netUnitPrice, taxCategory, lineTotal (Money objects)
- `Seller` — Seller party with VAT ID, legal info, address, bank, contact
- `Customer` — Buyer party with name, address, VAT ID
- `Money` — Value object (currency + amount in cents)
- `Address` — Street, city, postcode, country

### PDF/A-3 Embedding

When ZUGFeRD is enabled and no watermark is set:
- mPDF configured with `$mpdf->PDFA = true`
- XML embedded via `$mpdf->SetAssociatedFiles()` as `factur-x.xml`
- Watermark makes PDF/A-3 incompatible — XML not embedded, warning logged

## REST API Endpoints

All under `fluent-cart/v2/settings/` prefix, require `super_admin` permission:

| Endpoint | Method | Handler |
|----------|--------|---------|
| `pdf-templates/status` | GET | `getStatus()` |
| `pdf-templates/receipt` | GET | `getTemplates()` |
| `pdf-templates/receipt/{id}` | GET | `getTemplate()` |
| `pdf-templates/receipt/{id}` | POST | `saveTemplate()` |
| `pdf-templates/factory-default` | GET | `getFactoryDefault()` |
| `pdf-templates/saved` | GET | `getSavedTemplate()` |
| `pdf-templates/download` | POST | `downloadPdf()` — test download (base64) |
| `pdf-templates/create` | POST | `createTemplate()` |
| `pdf-templates/delete/{id}` | POST | `deleteTemplate()` |
| `pdf-templates/seller-details` | GET | `getSellerDetails()` |
| `pdf-templates/seller-details` | POST | `saveSellerDetails()` |

### Validation (saveSellerDetails)

- VAT ID or Legal Registration ID required when ZUGFeRD enabled
- Email format validated if provided
- IBAN format validated with regex: `/^[A-Z]{2}\d{2}[A-Z0-9]{4,30}$/i`

## Admin UI Components

| Component | File | Purpose |
|-----------|------|---------|
| `PdfTemplateIndex.vue` | Template list, Fluent PDF status check |
| `PdfTemplateEdit.vue` | Block editor for template design, test download, revert to default |
| `PdfTemplateSettings.vue` | E-Invoice/ZUGFeRD seller details form |
| `PdfTemplateRoute.vue` | Vue router wrapper |

### PdfTemplateEdit.vue Actions (three-dot menu)

- **Test Download** — POST to `pdf-templates/download`, returns base64 PDF for browser download
- **Revert to Default** — Fetches factory default, saves to server, reloads editor
- **Delete Template** — Only for custom (non-default) templates

## Dependencies

- **Fluent PDF plugin** (`fluent-pdf`) — Provides mPDF, font management, directory structure
- **mPDF** — PDF generation library (vendored in fluent-pdf)
- **Emogrifier** — CSS inlining for HTML (local copy in `app/Services/Libs/Emogrifier/`)
- **WordPress Block Editor** — Gutenberg blocks for template editing

## Common Patterns

### Amounts

All monetary values stored as BIGINT (cents). Invoice domain uses `Money` value objects:
```php
new Money('EUR', 1500) // €15.00
```

### Null-safe instanceof checks

Domain DTOs accept arrays; use `($data['key'] ?? null) instanceof ClassName` to avoid undefined key warnings on PHP 8.1+.

### Temp file cleanup

PDF files are generated to `PdfGeneratorService::getTempDirectory()`, must be unlinked after use (email sending, test download response).

### Filter hooks

- `fluent_cart/pdf_templates/mpdf_config` — Modify mPDF configuration array


# ZUGFeRD E-Invoice PDF — Deep Audit Report

Comprehensive audit of the ZUGFeRD/Factur-X e-invoice PDF feature in FluentCart.
Covers: data model compatibility, EN 16931 compliance, security, PDF pipeline, frontend/API, and edge cases.

---

## Feature Flow

```
Admin enables ZUGFeRD in Settings > PDF Templates > Settings
         │
         ▼
SellerDetailsService stores seller tax/contact/bank details
         │
         ▼
Order PDF generation triggered (email attachment or admin download)
         │
    OrderReceiptPdfService::generateReceiptPdf()
         │
         ├── Parse Gutenberg blocks → HTML
         ├── Replace smartcodes
         ├── Inline CSS (Emogrifier)
         ├── Strip z-index/position for PDF/A
         │
         ├── Check SellerDetailsService::isZugferdEnabled()
         │       │
         │       ▼  (if enabled)
         │   ZugferdXmlGenerator::generate($order)
         │       │
         │       ├── ZugferdProfileResolver → ZugferdEn16931Profile
         │       └── En16931ExportService::generateXml()
         │               │
         │               ├── En16931InvoiceMapper::map($order)
         │               │       ├── StoreSettings → Seller DTO
         │               │       ├── SellerDetailsService → VAT/tax/bank
         │               │       ├── Order billing_address → Customer DTO
         │               │       ├── OrderItems → InvoiceLine DTOs
         │               │       └── OrderTaxRates → tax rate map
         │               │
         │               ├── InvoiceCalculationEngine::calculate($dto)
         │               │       ├── Line net amounts (cents arithmetic)
         │               │       ├── Tax grouping by category|rate
         │               │       └── Header totals + due payable
         │               │
         │               ├── ZugferdEn16931Profile::validate($dto, $totals)
         │               │       └── BR-Z-02, mandatory fields
         │               │
         │               └── CiiSerializer::serialize($dto, $totals, $profile)
         │                       └── DOMDocument → CII XML string
         │
         ├── Create mPDF instance
         ├── If ZUGFeRD XML available + no watermark:
         │       ├── $mpdf->PDFA = true, PDFAauto = true
         │       └── $mpdf->SetAssociatedFiles([factur-x.xml])
         │
         ├── $mpdf->WriteHTML()
         └── $mpdf->Output() → temp PDF file path
```
