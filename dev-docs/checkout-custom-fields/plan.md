# Checkout custom fields — plan

Status: plan only, nothing built (2026-11-24).
Model: FluentBooking's booking-page custom fields (`fluent-booking-dev` + `fluent-booking-pro`, `develop` at 2026-11-23).

## How FluentBooking does it

- **Storage.** The field list is a JSON array in event meta `booking_fields` (`CalendarSlot::setBookingFields()`). Answers go into booking meta `custom_fields_data`.
- **Field shape.** A plain array: `index`, `type`, `name`, `label`, `placeholder`, `help_text`, `required`, `enabled`, `system_defined`, `disable_alter`, plus per-type extras (`options`, `date_format`, `min_date`, `max_date`, `max_file_allow`, `allow_file_types`, `default_value`, `terms_and_conditions`). Custom names are generated as `custom_<label>`. Display order is the array order.
- **One list.** `BookingFieldService::getBookingFields()` merges stored fields with the system fields (name, email, message, guests, location, phone, address, reasons), then filters it through `fluent_booking/booking_fields`.
- **Types.** 14, from `Helper::getCustomFieldTypes()` (filter `fluent_booking/custom_fields_types`): email, text, textarea, number, phone, radio, dropdown, multi-select, checkbox, checkbox-group, date, file, hidden, terms-and-conditions.
- **Admin.** `_QuestionSettings.vue` (list, move up/down) and `__EditQuestionFieldModal.vue` (edit one). Every change posts the whole array to `POST calendars/{id}/events/{event_id}/booking-fields`. `sanitizeBookingFields()` cleans it with an allowlist and a per-type filter `fluent_booking/save_event_booking_field_{type}`.
- **Render.** Localized as `form_fields`; `BookingForm.svelte` loops it with one `{#if field.type === …}` branch per type.
- **Submit.** `getCustomFieldsData()` loops the stored definitions, not posted keys, so unknown keys drop. It checks required fields, sanitizes by type and validates phone numbers. Hidden fields take the configured default. File fields keep only URLs inside the upload folder. Errors return a `WP_Error` → 422. Date min/max is checked separately.
- **Display.** `getFormattedCustomBookingData()` returns label, type and value for admin, emails and webhooks; hidden fields stay out of public output.
- **Pro adds.** The "Add question" button opens only with `has_pro` (UI gate only; the save route has no Pro check). File uploads (`UploadHandler`: enabled `file` fields only, type/size limits, cleanup with the booking, orphan sweep). The payment field via `fluent_booking/payment_booking_field`.

## Design for FluentCart

| Booking | FluentCart |
|---|---|
| Field list per event type, in meta | One store-wide list in its own option `_fc_checkout_custom_fields`, owned by Pro and fed to free's engine through `fluent_cart/checkout/custom_fields` |
| Answers in booking meta `custom_fields_data` | Answers in order meta `custom_fields_data` |
| Answer stores only the value; label looked up later | Answer stores label, type and value, so old orders read correctly after a field is renamed or deleted |
| One service owns defaults, sanitize, validate, format | Same: `CheckoutCustomFieldService` |
| Svelte form, one branch per type | Existing `FormFieldRenderer` (PHP): text, email, tel, number, textarea, checkbox, select |

Why a separate option: `CheckoutFieldsSchema::getFieldsSettings()` merges `_fc_checkout_fields` against fixed defaults and would need rework to hold a free-form list. The address field order already uses its own option for the same reason.

## Field types

All 14 booking types. Stored values follow booking so the two plugins read the same.
Today `FormFieldRenderer` handles `text`, `email`, `tel`, `number`, `textarea`, `checkbox`, `select`; the rest need new render code.

| Type | Customer sees | Stored | Server check | Render |
|---|---|---|---|---|
| `text` | Text input | String | `sanitize_text_field` | exists |
| `email` | Email input | String | `is_email` | exists |
| `textarea` | Multi-line box | String | `sanitize_textarea_field` | exists |
| `number` | Number input | String | numeric | exists |
| `phone` | Tel input | String | valid phone number | exists (`tel`) |
| `radio` | One choice from options | Chosen option | value in `options` | new |
| `dropdown` | Select box | Chosen option | value in `options` | exists (`select`) |
| `multi-select` | Select, several values | Array | every value in `options` | new |
| `checkbox` | Single checkbox | `Yes` / `No` | required ⇒ `Yes` | exists |
| `checkbox-group` | Several checkboxes | Array | every value in `options` | new |
| `date` | Native `<input type="date">` with `min` / `max` | `Y-m-d` | valid date, inside min/max | new |
| `file` | Upload box: allowed types, max files, max size | Array of file URLs | URL inside our upload folder; count ≤ max | new + upload endpoint |
| `hidden` | Nothing | Admin default | posted value ignored | new (trivial) |
| `terms-and-conditions` | Checkbox with HTML text | `Accepted` / `Not Accepted` | required ⇒ `Accepted` | new (reuse the `agree_terms` markup) |

Notes:
- Option lists are plain strings, as in booking. Checking a value against `options` is stricter than booking (booking only sanitizes) and stops crafted values reaching the order.
- `date` uses the browser date input instead of booking's custom picker and format setting.
- `file` is the only type with a server-side lifecycle: upload endpoint (enabled `file` field only, type/size limits), delete files when the order is deleted, sweep orphan uploads. Booking keeps this in Pro (`UploadHandler`).
- `hidden` values stay out of customer-facing output (receipt, portal, customer emails).
- `terms-and-conditions` HTML is saved through `wp_kses_post`.

## Phases

0. **Renderer types.** `FormFieldRenderer` renders all 14 type keys (adds `phone`, `dropdown`, `radio`, `multi-select`, `checkbox-group`, `date`, `file`, `hidden`, `terms-and-conditions`); existing `tel` / `select` callers unchanged. Branch `feat/checkout-custom-fields`.
1. **Service and storage.** Free `app/Services/CheckoutCustomFieldService.php`: return the filtered list; validate posted answers; format answers for display. Pro `CheckoutFields`: store the list and sanitize it on save (key allowlist, like `sanitizeBookingFields()`). Names are `custom_<label>` so they cannot collide with `billing_*` / `shipping_*`.
2. **Checkout submit.** In `CheckoutApi::validateData()`, loop the stored definitions and add errors in the existing `$errors[key][rule]` shape. Save answers with `$order->updateMeta()` right after the draft order is created, next to `fluent_cart/checkout/prepare_other_data`.
3. **Checkout render.** An "Additional information" section in `CheckoutRenderer`, built with `FormFieldRenderer`. Same section in `ModalCheckoutRenderer`, which has its own field code.
   - **Id and class.** A field may carry `id` and `class`. Admin-made fields don't have them (the admin UI offers neither); fields that developers add through the `fluent_cart/checkout/custom_fields` filter can pass them.
     - `id`: the field's own `id` if given, else `fct_custom_field_<name>`. The renderer needs it for `label for=`, `fct_wrapper_<id>` and option ids. Cleaned with `sanitize_html_class` at render.
     - `class`: string or array, each word cleaned with `sanitize_html_class`, MERGED with ours, never replacing: `fct_custom_field fct_custom_field_type_<type> fct_custom_field_<name> <dev classes>`. Note `wrapper_atts` in `FormFieldRenderer` replaces `class` (`wp_parse_args`), so build the merged string before passing it.
     - Filter fields arrive uncleaned (only Pro's stored list goes through `sanitizeFields()`), so render and validation must not trust their keys: escape on output, ignore unknown types.
   - Test: a filter-added field with `id` + `class` renders with that id and our classes plus theirs.
   - **Label setting:** input-like types (text, email, phone, number, textarea, dropdown) follow core: `label => ''`, placeholder = label + ` *`, so the docked / floating / placeholder label styles and joined borders apply. The admin placeholder setting does not apply to them. Types without a placeholder keep a visible label. Built as `CheckoutCustomFieldService::getRenderFields()`.
   - **Searchable select:** `searchable` (bool) on `dropdown` and `multi-select` turns the select into our `NiceSelect` (`resources/public/components/select/NiceSelect.js`), the same component as country/state. The original `<select>` keeps the value, so submit and autosave are unchanged.
   - **Groups:** optional `group` key (admin setting + filter). Flat, one level: the list stays a flat array of fields; no group objects, no groups inside groups. Consecutive fields with the same group render as one joined group, like the address fields: first and last fields take the checkout border-radius on their outer corners, middle fields are square. A field with no group renders alone with full radius. Choice types without a bordered input never join a group.
   - **Required marker:** the renderer shows `*` only when field data has `required_mark => true` (opt-in, because core fields put `*` in the placeholder). The custom-field mapping must set it for required fields.
   - **Errors by the field** (browser check 2026-11-24): today custom-field errors only show in one auto-hiding toast. `FluentCartCheckoutHandler.js` toasts object errors (~437-447); `handleErrorMessage` only fills containers listed in `#errorConfig`. Show each error under its field.
   - **Autosave** (browser check 2026-11-24): custom values are lost on reload; `WebCheckoutHandler` keeps only known keys in the cart's `form_data`. Keep `custom_*` keys (validated against the field list) and prefill from them.
4. **Admin editor (Pro).** A "Custom fields" card added to the checkout fields settings screen from Pro (through `fluentcart-admin-extension`): list, add/edit dialog, reorder. Save through a Pro route calling `CheckoutFields::saveFields()`. Free gets no save route.
5. **Show the answers.** Admin order view, receipt/thank-you page, customer portal order view, emails (smartcode per field), order REST/MCP output.
6. **Checkout block and builders.** The Gutenberg checkout is made of inner blocks (order notes has `CheckoutOrderNotesFieldBlock.jsx`), so custom fields need their own inner block or block checkout pages will not show them. Elementor, Divi, Bricks after.
7. **File upload — last (Pro).** Render markup and server validation already exist (phases 0–1). Still needed: upload endpoint (enabled `file` field only, type/size limits) returning URLs; checkout JS that uploads on select and keeps the URLs in the field (the checkout posts urlencoded, so a raw `File` arrives as `[object File]`); delete files with the order; orphan sweep. The release waits for this phase. Until then `getEnabledFields()` skips `file` fields, so they are not rendered, validated or saved; remove that line when this ships.
8. **Later.** Per-product or conditional fields.

## Open decisions

- **Free or Pro?** DECIDED 2026-11-24: **Pro owns the stored list; free has no Pro check** (WordPress.org forbids gating free code on a paid plugin). Free's `CheckoutCustomFieldService` is the engine (render, validate, save answers, autosave, display) and is inert by default: `getFields()` returns the `fluent_cart/checkout/custom_fields` filter applied to `[]`. FluentCart Pro (`app/Modules/CheckoutFields/CheckoutFields.php`) stores the list in option `_fc_checkout_custom_fields`, cleans it on save (`saveFields()` / `sanitizeFields()`) and adds it through that filter, stored fields first. Admin editor and file uploads live in Pro too. Any plugin can add fields through the filter.
- **Store-wide or per product?** Recommended: store-wide for v1. A cart holds many products, so per-product fields need mixed-cart rules.
- **Ship order of types.** DECIDED 2026-11-24: all 14 ship together. Phase 0 (below) extends `FormFieldRenderer` to all 14 first. File upload (endpoint, JS, cleanup) is built LAST, after every other phase. The `file` upload endpoint is Pro; free keeps `getUploadDir()` because answer validation checks URLs against that folder.

## Not yet checked

- Whether checkout autosave (`WebCheckoutHandler`) keeps unknown keys in the cart's `form_data`. If not, typed answers are lost on reload and phase 3 needs a change there.
- Renewal orders skip checkout, so they won't carry answers unless copied from the parent order.
- Personal data export and erase for the new order meta.
