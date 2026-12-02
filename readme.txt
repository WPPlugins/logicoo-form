=== Logicoo Form ===
Contributors: logicoo
Donate link: https://logicoo.dev/wordpress-solutions/logicoo-form-donations/
Tags: form builder, contact form, multi-step form, conditional logic, pdf
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.11.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Multi-step form builder with conditional logic, calculated totals, PDF, bookings with limited places and a clean entries screen. By Logicoo.dev.

== Description ==

Logicoo Form is a form builder for WordPress, developed by Logicoo.dev. Build contact, registration, quote, order and booking forms with a visual builder, split them into several pages, show or hide fields with conditional logic, calculate totals automatically and keep every submission in a dedicated, easy-to-use entries screen.

Every form works with plain HTML first: JavaScript only adds enhancements (step navigation, live summary, drag and drop uploads), so a form can still be filled in and submitted when JavaScript is disabled (except forms that use reCAPTCHA or a digital signature, see the FAQ). The plugin makes no remote calls by default and contains no tracking or telemetry. When it is uninstalled it removes its tables, forms, settings and stored files, unless you choose to keep them.

= Features =

* **Visual form builder** (meta box in the form editor): multiple pages that can be reordered and shown or hidden with conditions, drag and drop field ordering, column widths, AND/OR conditional logic between fields, field descriptions with links and bold or italic text, and a warning before leaving the page with unsaved changes.
* **Field types**: text, email, textarea, select, checkbox, radio buttons, two-column text, phone number, website (URL), date (typed or with a calendar, a single day or a date range), time, quantity, rating (stars or slider), total, total quantity, file upload, digital signature, hidden, section, free HTML and repeatable group.
* **Repeatable groups** (enabled per form): visitors add the same group of fields as many times as they need, for example one block per participant, product or contact, within a minimum and maximum you choose. Each item can be moved, duplicated, collapsed or removed, and each of these buttons except Remove can be hidden per group; the Add button can span the full width. Totals, conditions, notifications, PDF, CSV export, summary and "Save and continue later" handle every item, with an optional subtotal per item. Adding and removing items also works without JavaScript.
* **Works without JavaScript**: a single server-side submission handler processes AJAX and classic POST submissions in exactly the same way; after an error the form comes back with the answers filled in and each error next to its field. JavaScript progressively adds step navigation, page-by-page validation, the attachment dropzone and the +/- quantity buttons. Forms with reCAPTCHA or a digital signature field require JavaScript.
* **Email notifications**: several independent notifications per form, with fixed addresses and addresses taken from form fields in the recipient, Cc and Bcc, Reply-To, placeholders (`{field_id}`, `{ref}`, `{all_fields}`, `{summary}`, `{entry_status}`) and AND/OR sending conditions. Each notification is sent when the entry is saved, when it is confirmed or when it is cancelled. Uploaded files are attached by default only to notifications sent to fixed addresses; the generated PDF can be attached to any notification. The message is written with a visual editor (headings, bold, lists, links and images from the Media Library) and can contain conditional blocks: text that appears only when the answers match, with an optional text for the other case. Every email is sent with a plain-text version as well.
* **Calendar events (.ics)**: a notification can attach the event of the entry (date and time from the form, title, place and description you choose). Google Calendar, Outlook and Apple Calendar add it as an invitation, and the notification sent when the entry is cancelled removes it. After sending, an optional "Add to calendar" link lets the visitor download the event.
* **Entries screen**: paginated list with a search box (it finds words in the answers, the reference and the entry number, and updates the list while you type), filters by form, by category and by status, single and bulk deletion, details window, a direct link to each entry and CSV export. The details window downloads every attachment, signature and PDF of an entry in one ZIP file (requires the PHP zip extension, available on almost every hosting).
* **Numeric values and "Total" field**: assign a numeric value to each option of a select, checkbox or radio field, or a price to a Quantity field; a dedicated Total field sums the selected values (optionally multiplied by a linked Quantity field) with a live preview while the visitor fills in the form. The saved total is always recalculated on the server.
* **Quantity-based pricing**: price tiers per option or per Quantity field (per unit, progressive or package price), applied automatically in the Total field.
* **Bookings with limited places**: the Date field can show a calendar with only the days you allow (minimum notice, booking horizon, weekdays off, excluded dates), for a single day or a check-in and check-out range. The options of a select, radio or checkbox field can have a limited number of places, also per day when linked to a Date field, with an optional limit per day and a field for the number of people. Visitors see the places left, and two visitors can never take the last place together: the second one gets a clear message and keeps the answers already given. The entries screen shows the places taken and can rebuild the counters.
* **Entry statuses** (enabled per form): every entry is Pending, Confirmed or Cancelled. Change the status of one or more entries from the entries screen, with a history of every change; cancelling an entry frees its places. Entries still pending, for example while a payment add-on waits for the payment, can be cancelled automatically after the delay you choose.
* **Form categories** (off by default, enabled in the Settings): put each form in a category, create categories from the form editor, and filter the form list and the entries by category.
* **Live summary and review step**: a real-time summary of the values entered, and a review of all answers before the final submission.
* **PDF generation**: optionally generate a PDF when a form is completed, with logo, custom header and footer text and the form fields (including the signature). Admins can download it from the entries screen and attach it to notification emails.
* **Digital signature field**: an interactive drawing area (mouse or touch); the image is stored in a dedicated protected folder, never in the public media library. See the FAQ about its legal value.
* **Submission limits** per form: a maximum number of submissions per IP address, anonymous session, registered user or overall, or a maximum cumulative value of a field, with a customizable message.
* **Save and continue later**: visitors can save an unfinished form and receive an email with a link to resume it before a configurable expiry date.
* **Automatic cleanup (Autoclean)**: scheduled removal of entries older than a configurable number of days, including their uploaded files, signatures and PDFs. Off by default.
* **Statistics page**: views, submissions and conversion rate per form. Off by default; views are counted only while it is on.
* **Import / export**: export and import the configuration of a form as JSON (structure, notifications, settings and submission limits) and export entries as CSV. An imported form is created as a draft.
* **reCAPTCHA v2 / v3** by Google, enabled per form (see "External services" below).
* **Rate limiting** of successful submissions per IP address and form, with configurable threshold and window, and optional trusted proxies.
* **Privacy tools integration**: personal data export and erasure through the native WordPress privacy tools, plus an option not to store the sender's IP address and browser user agent.
* **Clean uninstall**: removes the plugin tables, all forms (also in the trash), all settings and temporary data, and the protected folder with uploaded files, signatures and PDFs, on every site of a multisite network, with an explicit option to keep the data.
* **Multilingual sites**: works with WPML, Polylang, TranslatePress and page translators such as GTranslate. Forms, messages and notifications appear in the visitor's language, each entry records that language, and answers to choices are saved in the site language so totals, conditions and exports stay consistent.
* **Translation ready**: every visible string uses the `logicoo-form` text domain; the source strings are in English, and translations are delivered by translate.wordpress.org.

= Free add-ons =

These free add-ons by the same author are published in the WordPress.org plugin directory:

* [Logicoo Form Payments & Shop](https://wordpress.org/plugins/logicoo-form-payments-shop/): Stripe and PayPal payments, one-off or subscriptions, and optional WooCommerce orders from form submissions.
* [Logicoo Form Address & Autocomplete](https://wordpress.org/plugins/logicoo-form-address-autocomplete/): an Address field with Google Maps suggestions (with your own API key) and an optional "Use my location" button.
* [Logicoo Form Quizzes & Scoring](https://wordpress.org/plugins/logicoo-form-quizzes-scoring/): knowledge quizzes, personality tests, lead scoring and self-assessments, with scores and results.
* [Logicoo Form Marketing & Automation](https://wordpress.org/plugins/logicoo-form-marketing-automation/): sends form contacts to Mailchimp, Brevo, Mailjet, ActiveCampaign, HubSpot or Kit (each needs its own account).
* [Logicoo Form Webhooks & Dynamic Population](https://wordpress.org/plugins/logicoo-form-webhooks-dynamic-population/): signed webhooks (also for Zapier and Make), entries created by other services, and fields prefilled or given options from WordPress, an API, Airtable or Google Sheets.

Logicoo Form works fully on its own: an add-on is only needed if you want its features.

== External services ==

This plugin can make the following calls to external services. They are never enabled by default.

* **Google reCAPTCHA** (v2 or v3): if an administrator enables reCAPTCHA for a form, the visitor's browser loads Google's script from `https://www.google.com/recaptcha/...` and the server sends a verification request to `https://www.google.com/recaptcha/api/siteverify` (the token generated by the widget and, unless IP anonymization is enabled in the plugin settings, the sender's IP address). This only happens when the administrator has entered their own reCAPTCHA keys and enabled the feature on at least one form. Google's [Terms of Service](https://policies.google.com/terms) and [Privacy Policy](https://policies.google.com/privacy) apply.

The "Check protection" button in the "Status and Support" tab, when an administrator clicks it, requests one of the protection files of the private upload folder from the site's own address, to tell whether the folder can be read from the web; nothing is sent to any other address.

No other remote calls, tracking or telemetry are present in the plugin. In particular, the plugin does not include any self-hosted update checker: updates are delivered exclusively through WordPress.org.

== Privacy ==

Logicoo Form stores the submissions sent through the forms published on your site: the submitted values, the submission date, and the sender's IP address and browser user agent (both can be disabled with one option in the plugin settings). If a form has a submission limit per registered user or per anonymous session, the user ID or a random browser identifier (stored in a first-party cookie) is saved with the entry. This data stays in the plugin's table until an administrator deletes it manually, until it is removed by Autoclean if enabled, by a personal data erasure request, together with its form when the form is deleted permanently, or until the plugin is uninstalled (unless the administrator has explicitly chosen to keep the data).

The plugin integrates with the native WordPress privacy tools: a personal data export request for an email address finds every entry that contains it or that was sent by that registered user. An erasure request deletes the entries that belong to that person (the address is in the form's identifying email field, by default the first Email field, or the entry was sent by that registered user) and, in entries of other people that mention the address, anonymizes only the address. WordPress keeps a whole personal data export in a single database value: for a person with thousands of entries (roughly 1,500 for every MB of the MySQL `max_allowed_packet` setting) WordPress may leave the later entries out of the export file without showing an error. Raising `max_allowed_packet` avoids it.

Uploaded files, signature images and generated PDFs are stored in a dedicated subfolder (`logicoo-form-private/`) that is never given a public URL: they can only be downloaded from the entries screen by an authenticated administrator with the required capability, or through a download link that an active add-on creates for one file, which works without signing in and expires after the time the add-on sets (at most 30 days). Logicoo Form itself never creates such links. The plugin writes deny-all protection files for Apache (`.htaccess`) and IIS (`web.config`) in that folder and restores them before every write; Nginx ignores those files, and Apache ignores `.htaccess` when the server configuration does not allow it (`AllowOverride None`): in those cases the matching rule shown in the "Status and Support" tab (Nginx or Apache) must be added to the server configuration. The "Check protection" button in that tab tells whether the folder can be read from the web. These files are deleted together with their entry and when the plugin is uninstalled, unless the administrator has chosen to keep the data.

If a form uses limited places, the plugin counts the places taken for each option and day and records which entry took them; the record is deleted with the entry, and the counters and records are removed when the plugin is uninstalled, unless the administrator has chosen to keep the data. If a form uses entry statuses, the status of each entry and a history of its changes (date, previous and new status and, for a change made in the entries screen, the ID of the user who made it) are stored with the entry and deleted with it.

A calendar invitation attached to a notification names the site's sender address as organizer and the visible recipients of that notification (To and Cc, never Bcc) as attendees, and contains only the title, place and description chosen by the administrator. The file is written for a moment in the server's temporary folder and deleted right after sending. The optional "Add to calendar" link shown after sending works for one hour and only for that entry; the file it downloads names no organizer or attendees.

To make entries searchable, the plugin keeps a plain text copy of the values of each entry in a dedicated table. The copy is updated when the entry changes or is anonymized, deleted together with the entry, and removed when the plugin is uninstalled, unless the administrator has chosen to keep the data.

After a submission without JavaScript, the outcome (and, after an error, the submitted values, to fill the form in again) is kept for at most 15 minutes and deleted as soon as the page shows it.

Fields that an add-on declares sensitive, such as a password, are never stored: their value is used only while the form is sent and is not kept in the entry, in drafts, in emails, in the PDF or in exports.

If a form has "Save and continue later" enabled, an unfinished submission can be temporarily stored together with the email address supplied by the visitor for sending the resume link. The draft is deleted when the form is submitted from its resume link, and otherwise by a daily cleanup when it expires.

== Installation ==

1. Upload the `logicoo-form` folder to the `/wp-content/plugins/` directory, or install the plugin from the Plugins screen in WordPress.
2. Activate the plugin through the Plugins screen.
3. Go to **Logicoo Form → Add New**, build your form and publish it.
4. Insert the form in any page or post with its shortcode (shown in the form list and in the form editor): `[logicoo_form id="123"]`.

== Frequently Asked Questions ==

= Does Logicoo Form send data to external services? =

Only if an administrator explicitly enables reCAPTCHA for a form (see "External services" above). The "Check protection" button contacts only your own site. No tracking or telemetry is present.

= What happens to the collected data when I uninstall the plugin? =

The plugin tables, all forms, all plugin settings and the protected folder with uploaded files, signatures and PDFs are removed, on every site of a multisite network, unless the administrator of a site has enabled the option to keep the plugin data on uninstall in the Settings screen.

= Does the form work when the visitor has JavaScript disabled? =

Yes, for every form that has neither reCAPTCHA nor a "Digital signature" field enabled: the submission is processed in exactly the same way by the same server-side component used for JavaScript submissions. A form with reCAPTCHA enabled requires JavaScript, because of a limitation of the reCAPTCHA product itself; the same is true for a form with a "Digital signature" field, since the drawing area is an interactive `<canvas>` with no native HTML equivalent. "Save and continue later" is a progressive enhancement: the save button only appears when JavaScript is enabled, but its absence never prevents the form from being filled in and submitted normally. After a submission without JavaScript the visitor comes back to the same page: on success they see the confirmation message, otherwise the form is shown again with the answers already filled in and each error next to its field. Files must be selected again after an error, because browsers never keep them. Payment fields added by other plugins may require JavaScript.

= Does the "Digital signature" field have legal value? =

**No, it is not a qualified electronic signature.** Despite its name (chosen to be immediately understandable to the end user), this field captures a simple graphic stroke drawn with a mouse or touch. It is a **simple electronic signature**, not based on digital certificates or PKI infrastructure, and it does not meet the requirements of a qualified electronic signature (for example under the eIDAS regulation in the European Union). Its evidential value is limited to the graphic stroke itself plus the context metadata collected automatically with each submission (IP address, browser/user agent, date and time). Before using this field for documents that require legal evidential value (binding contracts, consents with specific regulatory requirements, and so on), check with a legal advisor whether this level of electronic signature is adequate for your use case.

= Does PDF generation require anything special on the server? =

The built-in PDF generator (the `dompdf/dompdf` library, bundled with the plugin: no additional download, no network calls) needs the PHP DOM and mbstring extensions, present on almost every hosting; without them no PDF is generated, and the submission is never blocked. If the server also has the PHP **GD** extension (available on almost all modern shared hosting), the generated PDFs embed the form logo and the digital signature as real images. If GD is not available, the document is still generated in full, with a short placeholder text instead of the image: a PDF is never missing and a submission is never blocked for this reason.

= Are there add-ons? =

Yes. Free add-ons published in the WordPress.org directory add payments, address suggestions, quizzes and scoring, sending contacts to email marketing and CRM services, and webhooks with prefilled fields and dynamic options. Each one is listed, with its link, in the "Free add-ons" section of the description.

= Can I accept payments or sell products with my forms? =

Yes, with the free add-on Logicoo Form Payments & Shop, listed in the "Free add-ons" section of the description: Stripe and PayPal payments, one-off or subscriptions, and optional WooCommerce orders created from form submissions.

= Can visitors fill in the same fields several times, for example one block per participant? =

Yes. Turn on "Repeatable fields" in the form's Features settings, add a "Repeatable group" field and put the fields to repeat inside it. You choose the minimum and maximum number of items (the highest maximum is set in the plugin settings: 20, 50 or 100). Items added but left untouched beyond the minimum are not saved. Notifications can list every item (`{all_fields}`) or a single value with `{group_id:N:field_id}` (the form builder shows it ready to copy in the properties of each field of the group); the Reply-To can be an Email field of the group, from the first item or from all items. The entries screen, PDF and CSV export show one section or set of columns per item.

= Can I take bookings for events with limited places? =

Yes. Choose the calendar for a Date field and set the days visitors can pick, give the options of a select, radio or checkbox field a number of places (per day if you link the Date field) and turn on entry statuses in the form settings. Visitors see the places left and get a clear message if the last place is taken while they fill in the form. In the entries screen you confirm or cancel bookings, and a cancelled booking frees its places. Notifications can attach the event to add to the calendar, and send a second email when a booking is cancelled. With the free add-on Logicoo Form Payments & Shop, a booking waiting for its payment keeps its place and is confirmed when the payment succeeds.

= Can notification emails include formatting, images and text that depends on the answers? =

Yes. The message of each notification is written with the WordPress visual editor: headings, bold, lists, links and images from the Media Library. "Insert field" adds the answers where you want them. Conditional blocks add text only when the answers match (for example a paragraph for one option of a radio button), with an optional text for the other case; you place them in the message with "Insert block". Each email is sent with a plain-text version for email programs that do not show HTML. Scripts and page styles are removed when you save, and many email programs show images only after the reader allows it.

= Does Logicoo Form work on multilingual sites? =

Yes, with WPML, Polylang, TranslatePress and plugins that translate the page such as GTranslate. With WPML or Polylang, the texts of a form are registered as strings when you save it, in a group named "Logicoo Form – form title (#ID)": translate them in WPML (Translation Dashboard) or in Polylang (Languages → Translations), and the form appears in the language of the page. For existing forms, save them once or choose "Register translations" in the bulk actions of the form list. With TranslatePress or GTranslate every text of the form is in the page and is translated with it. Each entry records the visitor's language (column and filter in Entries, column in the CSV export), while answers to Radio, Select and Checkbox fields are saved in the site language. Notifications to the visitor are sent in the visitor's language and the others in the site language; the "Language" setting of each notification changes this. Nothing changes on sites with one language.

= Where can I get support? =

Please use the support form on our website: https://logicoo.dev/wordpress-solutions/logicoo-form-support/ — it is the fastest way to reach the development team, and you can attach screenshots and your system report. Short questions are also welcome in the WordPress.org support forum, where we answer publicly.

== Screenshots ==

1. A catering order form on the front end: package choice, guest quantity, automatic total and a live summary of the answers.
2. A multi-page event registration form with progress bar, dropdown, radio buttons, checkboxes, star rating and a Back button.
3. The visual form builder: add fields from the palette, arrange pages and edit each field's properties.
4. The Entries screen lists every submission, with search, form and category filters, CSV export and bulk delete.
5. The entry details window shows all submitted answers, grouped by form page.
6. The Statistics screen: daily submissions, views and conversion rate for one form or all forms.
7. A repeatable group on the front end: one item per participant, each with its own subtotal and move, duplicate, collapse and remove actions, plus the form total.
8. A repeatable group in the form builder: add fields to the group and set its options in the field properties.
9. A booking form: the calendar shows only the days that can be chosen, and each session shows the places left for the chosen date.
10. Entries of a booking form: the places taken per day and option, with a Recount button, and the status of each entry.
11. A notification in the form settings: the message written with the visual editor, the "Insert field" and "Insert block" buttons, and a conditional block with its conditions and its text for the other case.

== Changelog ==

= 1.11.0 =
* New: compatibility with WPML and Polylang. The texts of each form (labels, descriptions, options, page titles, buttons, messages and notifications) are registered as translatable strings, grouped by form, and shown in the language of the page. Existing forms are registered when they are saved or with the new "Register translations" bulk action.
* New: each entry records the visitor's language, shown in Entries (column and filter) and exported in the CSV.
* New: each notification is sent in the language of its recipient: the visitor's language for addresses taken from the form, the site language for fixed addresses. A "Language" setting chooses another rule, and the attached PDF follows the same language.
* Improved: answers to Radio, Select and Checkbox fields are saved in the site language whatever language the visitor sees, so conditions, totals, places, statistics and the CSV export work on one value.
* Improved: TranslatePress, GTranslate and other plugins that translate the page now translate every text of the form, including new items of repeatable groups, the calendar and the messages read by screen readers. A form resumed with "Save and continue later" keeps the language in which it was saved.
* Fixed: with TranslatePress, notification emails could mix two languages and the answers of the visitor could be saved in the TranslatePress dictionary. Emails are now written in one language, and their content is never saved by translation plugins or sent to automatic translation.
* Improved: a few messages of the plugin were rewritten as whole sentences, so they can be translated correctly.
* New: extension points for add-ons: texts to translate, translated texts, the language of an entry, and emails of add-ons protected from translation plugins.
= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.11.0 =
Compatibility with WPML, Polylang, TranslatePress and GTranslate: forms, messages and notifications in the visitor's language, and the language saved with each entry. Fixes mixed-language emails with TranslatePress. Sites with one language do not change. No database changes.

= 1.10.0 =
Validation errors written in the page, a visual editor with images and conditional blocks for notification messages, a plain-text version of every email, and sensitive fields of add-ons never stored. Existing forms and notifications keep working. No database changes.

= 1.8.0 =
Bookings with limited places, a calendar for the Date field, entry statuses and calendar events in notifications. Two database tables are added automatically; existing forms do not change.

= 1.7.0 =
Search in Entries, optional form categories, a Hidden field and new extension points for add-ons. Existing forms and entries are not changed. Adds one database table, created automatically on update.

= 1.6.2 =
Background tasks of add-ons no longer wait for the next form submission when another plugin runs its scheduled tasks at the same time. No database changes.

= 1.6.1 =
Fixes required Checkbox fields with several options: the form can now be sent with any option checked, not only the first one. No database changes.

= 1.6.0 =
New extension points for add-ons that send entries to other services: a background queue, encrypted API keys, safe HTTPS requests and an entry status. Existing forms, entries and notifications are not changed. Adds two database tables, created automatically on update.

= 1.5.0 =
Conditions for whole pages, page reordering, links and formatting in field descriptions, Reply-To from repeatable groups, an unsaved changes warning and new extension points for add-ons. Existing forms and entries are not changed. Adds one database table, created automatically on update.

= 1.3.1 =
Several form fields, Cc and Bcc in email notifications, screen reader fixes for the live summary and the totals, and form builder fixes for copying field IDs and editing options. Existing notifications work as before. No database changes.

= 1.3.0 =
Adds repeatable groups of fields, switched on per form, and a ZIP download of all the attachments of an entry. Existing forms and entries are not changed. No database changes.

= 1.2.0 =
Forms with a visible field of an inactive add-on (for example a payment field) are no longer sent without it. No database changes.

= 1.1.0 =
Adds extension points for add-ons and fixes the star rating when resuming a saved form. No database changes.

= 1.0.0 =
Initial release.
