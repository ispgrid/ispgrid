# Contributing to ISPGrid

Thanks for helping. Work on a branch from `master` (no `/` in branch names), keep commits small with a short
imperative subject, and run `php artisan test --compact` and `vendor/bin/pint --dirty` before opening a pull request.
Every UI string goes through `__()` and needs a Hindi entry in `lang/hi.json`.

Questions go to [Discussions](https://github.com/ispgrid/ispgrid/discussions), bugs and feature requests to Issues,
and security problems to private reporting (see `SECURITY.md`). Everyone taking part follows the
[Code of Conduct](CODE_OF_CONDUCT.md).

## Add a language

The panel is written in English; every other language is a translation file. Hindi (`hi`) is the example to copy.

1. Copy `lang/hi.json` to `lang/<code>.json` (`<code>` as in Laravel, e.g. `ta`, `bn`, `pt_BR`) and translate the
   values. The keys are the English text, so leave them as they are. Keep every `:placeholder` (`:count`, `:name`) and
   the `|` between the singular and plural forms of a string.
2. Copy `lang/hi/` to `lang/<code>/` and translate Laravel's own messages there (`auth.php`, `pagination.php`,
   `passwords.php`, `validation.php`).
3. Add the language to `locales` in `config/app.php`, with its name written in that language:
   `'ta' => 'தமிழ்',`. It then shows in App settings and on each staff member's Profile.
4. If Geist has no letters for the script, add a font: put an OFL-licensed `.ttf` in `resources/fonts`, add an
   `@font-face` with the script's `unicode-range` in `resources/css/app.css` (see Noto Sans Devanagari), add it to
   `--font-sans`, and name it under "License" in `README.md`.
5. Run `php artisan test --compact tests/Feature/Support/TranslationsTest.php`. It fails for any string the panel
   uses that the new file lacks, and for a translation that drops a `:placeholder`.

Translate only the panel. Values that reach FreeRADIUS and the NAS (plan names, attribute values, messages sent to the
NAS) must stay in English letters; the panel refuses anything else.

## Add a notification provider

A provider delivers one message on one channel (SMS or WhatsApp). It decides nothing else: the panel picks the
customers, fills the values, stops duplicates, retries, logs and keeps keys secret.

1. Create `app/Notifications/Providers/YourProvider.php` implementing `App\Notifications\Contracts\Provider`:
   - `key()`: lowercase and stable (it is stored in rules and the log), e.g. `textlocal`.
   - `settingFields()`: connection settings as `SettingField`s. Mark API keys `'secret'`.
   - `templateFields()`: what a rule fills in to pick a template (a template ID, or a name and language).
   - `send(OutgoingMessage $message)`: call the API with a 15 second timeout and return `SendResult::sent($id)` or
     `SendResult::failed($reason, retryable: ..., retryAfterSeconds: ...)`. Map every API error; mark rate limits,
     server errors and temporary outages retryable. Throw only when the API cannot be reached.
   - `testConnection()`: check the key without messaging anyone, or return false from `supportsConnectionTest()`.
   - Only if the provider's templates cap the length of one value (India's DLT SMS rules allow 30 characters), also
     implement `App\Notifications\Contracts\LimitsValueLength`; values are then cut to `maxValueLength()`. Without
     it every value is sent whole.
   - A provider without approved templates that sends the rule's own text (like WAHA) implements
     `App\Notifications\Contracts\SendsRuleText` and returns no `templateFields()`: the rule form then asks for the
     message text, and `$message->text` carries it filled in. One that can send files also implements
     `App\Notifications\Contracts\SendsFiles` and gets the invoice or receipt PDF in `$message->attachments`.
   - When the provider is not at fault (its server is down, or the service limits sending for a while), return
     `SendResult::held($reason, $retryAfterSeconds)`: the message waits without using one of its tries.
2. Register it in `AppServiceProvider` next to the built-ins: `$registry->registerProvider(YourProvider::class);`.
3. Add an entry to the `providers` dataset in `tests/Feature/Notifications/ProviderContractTest.php` with fake
   responses for a sent message, a refusal that echoes the key back, and a rate limit of 30 seconds. Every contract
   test must pass. Add a test of the exact request your API expects (see `WacrmWhatsAppTest.php`). A rule-text
   provider has no template to put in that dataset: give it its own test file instead (see `WahaWhatsAppTest.php`).

Checklist: no secret in any returned reason; no secret in URLs (use headers); values sent in the given order;
the number sent in the format the API wants (`$message->to` is E.164, e.g. `+919876543210`).

## Add a trigger

A trigger is a kind of event rules can send on.

1. Create `app/Notifications/Triggers/YourTrigger.php` implementing `App\Notifications\Contracts\Trigger`:
   - Scheduled (`scheduled()` true): `due()` returns the query of customers due now, by calendar day, so a run that
     falls outside the sending hours is caught up later. Event triggers return an empty query and are fired with
     `app(Notifier::class)->fire(YourTrigger::key(), $account)` where the event happens, inside its transaction.
   - `onceKey()`: unique for each message that must go out once. Include what makes a new message right (the
     expiry date for reminders, the recharge id for a recharge).
   - `placeholders()`: the values this trigger can fill, from `App\Notifications\Placeholders`.
2. Register it in `AppServiceProvider`: `$registry->registerTrigger(YourTrigger::class);`.
3. Test it like `tests/Feature/Notifications/TriggersTest.php`: who is due at a frozen time, the date edges, and that a
   second run sends nothing.

## Add a country's tax

Invoices work out tax through `App\Billing\Tax\TaxSetup`; core ships No tax, One tax (any country) and India GST. A
country with its own rules (UK VAT with reverse charge, several rates) is one new class:

1. Create `app/Billing/Tax/YourTax.php` implementing `TaxSetup`:
   - `id()`: lowercase and stable (it is stored on every invoice), e.g. `uk-vat`. `label()`: the name on the settings page.
   - `countries()`: the ISO codes it is offered for (`['GB']`), or null for every country.
   - `components($config, $context)`: the taxes of one sale as `TaxComponent`s (name and rate). `$context` holds the
     customer's place of supply when `usesPlaceOfSupply()` is true; India uses it to choose IGST or CGST and SGST.
   - `configDefaults()` and `configRules()`: its settings fields (`tax.rate`, ...) with their defaults and rules.
   - `totalRate()`, `totalName()`, `itemCodeLabel()` (a column such as SAC/HSN, or null), `invoiceTitle()`.
2. Register it in `AppServiceProvider`, in the `TaxSetups` list next to the built-ins.
3. Add its fields to the Tax card of `resources/views/pages/system/billing-settings/billing-settings.blade.php`.
4. Test it like `tests/Unit/Billing/InvoiceCalculatorTest.php`: a sale at home, a sale elsewhere if that differs, and
   the rounding of each tax line. Invoices, the PDF and the lists only read the tax lines, so nothing else changes.

## Add a payment gateway

Quick pay sends the customer to a gateway and back. A gateway only talks to its provider: the panel works out what
is due, keeps every attempt, records the payments and renewals, and tells the customer. Core ships Paytm; an add-on
registers another the same way.

1. Create a class implementing `App\Contracts\PaymentGateway` (core: `app/Payments/YourGateway/YourGateway.php`):
   - `key()`: lowercase and stable (it is stored with every attempt), e.g. `razorpay`. `label()`: the name customers
     and staff see; the gateway's payment method is called "Online (label)".
   - `currencies()`: the ISO codes it can charge in. It cannot be turned on for another currency.
   - `settingFields()`: merchant ids and keys as `SettingField`s (mark keys `'secret'`), test or live, and a host
     override: gateways move their domains, so never rely on a constant alone.
   - `start($payment, $returnUrl)`: open the payment at the provider (amount `$payment->amount`, order id
     `$payment->public_id`; pass the provider's own order id as `orderId` when it differs, it is kept as
     `gateway_order_id`) and return a `GatewayStart`: `redirect()`, a self-posting `form()`, or the provider's
     `script()`. Throw `GatewayUnavailable` when the provider refuses. Send no customer name, phone or email unless
     the provider requires it.
   - `status($payment)`: ask the provider server to server and return a `GatewayResult`. This is the only thing
     that decides `Paid`, with the amount (two decimals) AND the `currency` (ISO code) taken from the provider's
     answer: an attempt whose amount or currency differs is never recorded. Only when the provider's answer carries no
     currency, leave it null or use the one code `currencies()` allows. Unknown or error answers are `Pending`
     (also when the provider cannot be reached); `Failed` only for a final provider state. Leave signatures, tokens
     and keys out of `raw`.
   - `verify($request)`: return the `public_id` of an attempt of your own gateway (filter by `gateway` = your key),
     or null. A return may be unsigned: then it resolves only the `attempt` query parameter, which the return URL
     always carries. A webhook must prove itself: check the provider's signature with `hash_equals`, or ask the
     provider's verify API. Nothing from the request is ever used as the payment outcome, it only says "check now".
     A null for a webhook is answered with a 404 so the provider retries; select only the events you handle.
   - `$returnUrl` already has a query string: append extra parameters with `&`.
   - Needs the customer's phone or email? Implement `App\Contracts\NeedsCustomerDetails` and read the values with
     `App\Payments\CustomerDetails::for($account)`. Never invent a value: the gateway is hidden for a customer who
     lacks one.
2. Register it: in core, in `AppServiceProvider` next to Paytm; in an add-on, in its service provider,
   `app(PaymentGateways::class)->register(YourGateway::class)`.
3. Test it like `tests/Feature/Payments/PaytmGatewayTest.php` with `Http::fake()`: the exact request and its
   signature, the status mapping, and a forged return and webhook refused. `tests/Fakes/FakeGateway.php` is the
   smallest complete gateway.

Helpers for gateways: add the marker interface `App\Contracts\UntestedGateway` until a live payment is confirmed
(the settings card then warns staff to make a small payment first), convert amounts with
`App\Payments\GatewayAmount` (decimal strings to paise or cents and back, never floats), and call a provider with the
`App\Payments\Concerns\CallsGatewayApi` trait (`sendJson()`, `sendForm()`), whose errors never carry keys or response
bodies. A provider's browser script is handed off with `GatewayStart::script` and an `init` partial under
`resources/views/pay/init/` (core only); pass values to it only through `@js`.

Abilities a gateway may add later (refunds from the panel, pay links in reminders) come as small extra interfaces,
so `PaymentGateway` itself does not change.

## Write an add-on

An add-on is a Composer package that adds a feature without changing core. Start from the
[add-on template](https://github.com/ispgrid/addon-template), and follow the
[guide](https://github.com/ispgrid/addons/blob/master/docs/creating-an-addon.md) (it also has an agent skill). This
section is the API reference: what an add-on may use, and since which core version. `ispgrid/ipdr` (Session records)
is a full example.

- **composer.json:** `"extra": {"ispgrid": {"name": "Shown name", "core": ["0.1"], "providers": ["Vendor\Pkg\PkgServiceProvider"]}}`.
  Its `description` is shown on System, then Add-ons.
  The settings page, customer tabs and cards, `PrivateFile`, the `addons` disk and `paths` arrived in core 0.1.1. The
  installer picks the newest add-on version that lists the running series, so a 0.1.0 server can receive yours: check
  for what you use (`class_exists(AddonSettings::class)`) and keep working without it, above all keep any data safe.
  `core` lists the core minor series it supports; core loads only add-ons that list the running series. Do not use
  `extra.laravel`: core registers the providers itself.
- **What it may use:** `App\Contracts` (`SessionKeeper`, `CustomerFormTab`, and since core 0.1.7 `PaymentGateway`
  with the `App\Payments\PaymentGateways` registry), the registries `App\Support\Permissions`,
  `App\Support\Navigation\Navigation`, `App\Support\SessionKeepers` and those in `App\Support\Addons`
  (`AddonSettings`, `CustomerFormTabs`, `CustomerTabs`, `CustomerCards`, and since core 0.1.30 `SelfcareSections`,
  `DashboardCards` and `CustomerColumns`, and since core 0.1.37 `DashboardAttention` and `DashboardPanels`),
  `App\Support\Addons\PrivateFile`, `AppSetting::valueOf()` and
  `AppSetting::put()`, `ActivityFormatter::addEventLabel()`, the Livewire concerns `AuthorizesEveryRequest` and
  `ShowsToasts`, the `x-ui.*` Blade components, and core actions such as `RechargeAccount`. Everything else in core
  is internal and may change in any release. Since core 0.1.4 `RechargeAccount::handle()` takes two optional
  trailing arguments, a `RechargeKind` and the id of the staff member the recharge is recorded for; calls with the
  first six keep working. Since core 0.1.6 it takes a ninth, `App\Billing\ChargeOptions` (an adjusted price, the
  payment taken now, an invoice already issued); without it an invoiced recharge gets an unpaid invoice.
- **Customers an add-on makes (core 0.1.27):** `App\Actions\Customers\CreateAccount::handle($columns, $source)` creates
  one customer, Inactive and without a plan, with its FreeRADIUS rows, the next account ID and a "Created" entry; it
  sends no message. `$columns` may hold only `username`, `password`, `fullname`, `service_type` (required), `mobile`,
  `email`, `remarks`, `mac_type`, `nas_id`, `connection_type_id`, `billing_free` and `notifications_off`; `$source`
  names your add-on (lowercase letters, digits and `-`) and is stored in `accounts.source`. A taken username throws
  `UniqueConstraintViolationException`. `RechargeAccount` then gives it a plan and makes it Active.
  `SetAccountStatus::handle($accountId, AccountStatus $status, $remark)` and `DeleteAccount::handle($accountId)`
  change the status or soft delete, as the customer page does; when the first returns true, or after a delete, queue
  `DisconnectAccount::dispatchIfOnline($username, DisconnectReason::StatusChanged)` (or `Deleted`) after your
  transaction. The customers list and the dashboard counts leave customers with a source out unless staff pick them
  in the Source filter. You may read `App\Models\Account` and `App\Models\Plan` (never write them yourself) and query `Account::query()->core()`
  for customers staff made. Check `class_exists(CreateAccount::class)` on older cores.
- **Views:** Livewire multi-file components and core's `x-ui.*` components (no Flux, no logic in Blade). Core builds
  its CSS from its own views only, so a Tailwind class that core does not use has no CSS in an add-on view; menu and
  button icons are the names in `App\Support\Heroicons`.
- **Menu:** put your pages in the `addons` group ("Add-ons", between Notifications and System; hidden while empty):
  `new NavItem('addons', ...)`. A big add-on may register its own group with an order between 35 and 40.
- **Settings:** register one Livewire component, `app(AddonSettings::class)->register('vendor/pkg', 'pkg::settings',
  'your-permission')`. It shows under your add-on on System, then Add-ons, to staff with that permission (bring your
  own box on Roles; don't reuse "App settings"). Store values with `AppSetting::put()` under keys named for your
  add-on, `<prefix>.<name>` (e.g. `ipdr.keep_days`, at most 100 characters), and check the permission again in every
  action that saves.
- **A tab in the customer form:** implement `App\Contracts\CustomerFormTab` and register it,
  `app(CustomerFormTabs::class)->register(YourTab::class)`. Core saves it with its own Save button: your partial binds
  `wire:model="addonTabs.<key>.<field>"`, your `rules()` are checked with the rest of the form (that state comes from
  the browser, so validate every value), `save()` writes your rows inside core's transaction (it may run again on a
  deadlock retry, so keep it repeatable) and `saved()` runs once after the commit, for work a rollback cannot undo,
  such as storing files. `warnings()` puts an amber dot on the tab and its sentences in the message after saving; the
  save still happens. `visible()` is asked again when saving, and state for a tab the staff member cannot see is
  dropped.
- **A tab on the customer page:** a Livewire component that takes `accountId`, registered with
  `app(CustomerTabs::class)->register('documents', fn () => __('Documents'), 'pkg::customer-tab', fn (User $user,
  Account $account): bool => ..., 50)`. The key is the tab's name in the page address (`?tab=documents`): lowercase
  letters, digits and `-`, not one of core's tabs. Core's tabs have orders 10 (Details), 20 (Connection),
  30 (Sessions), 70 (Recharges), 75 (Billing), 80 (Messages) and 90 (Activity); only the open tab is rendered. `CustomerTabs` arrived in core
  0.1.2: on 0.1.1, check `class_exists(CustomerTabs::class)` and register a card instead.
- **A card on the customer page:** a Livewire component that takes `accountId`, registered with
  `app(CustomerCards::class)->register('pkg::customer-card', fn (User $user, Account $account): bool => ..., 50)`.
  Cards show at the end of the Details tab; prefer a tab for anything longer than a few lines.
- **A section on the Selfcare home (core 0.1.30):** a Livewire component registered with
  `app(SelfcareSections::class)->register('pkg::selfcare-section', fn (Account $account): bool => ..., 50)`. Sections
  show after core's (after Bills), before the links at the bottom. Core passes the component nothing: take the
  customer from `App\Http\Middleware\SelfcareSession::account()` in every render and action, never from an id or a
  public property, which the browser can change. Pages of your own behind the Selfcare login:
  `Route::middleware(['web', 'selfcare'])->prefix('selfcare/pkg')->name('selfcare.pkg.')`, Livewire pages with the
  `layouts::public` layout.
- **A card on the dashboard (core 0.1.30):** `app(DashboardCards::class)->register('pkg-thing', 'attention', fn (User
  $user): ?array => ..., 50)`. The group is `attention`, `customers`, `renewals` or `money`; the closure returns
  `['label' => ..., 'value' => 12, 'href' => ..., 'tone' => 'amber', 'icon' => 'signal', 'hint' => ...]` (only label
  and value are required; tone is neutral, green, amber or red, and a warning tone in Needs attention turns its heading
  red), or null to leave it out, for example without your permission. It runs on every dashboard load: read your own
  database, never a remote server. A card that throws is left out and reported.
- **Items in Needs attention (core 0.1.37):** `app(DashboardAttention::class)->register('pkg', fn (User $user):
  array => [...], 50)`. The closure returns a list of items, `['title' => ..., 'value' => 3, 'detail' => ..., 'href' =>
  ..., 'tone' => 'red', 'icon' => 'signal']` (only title and value are required; tone is amber or red, amber when
  left out), or an empty list when nothing needs attention or the staff member may not see it. An item whose value is
  0 is left out. Every layout lists them with core's own warnings, red first. Same rules as a card: your own
  database only, and a closure that throws is left out and reported. A card in the `attention` group with an amber
  or red tone also joins that list, so use one or the other for the same thing.
- **A panel on the dashboard (core 0.1.37):** `app(DashboardPanels::class)->register('pkg::dashboard-panel', fn (User
  $user): bool => ..., 50, wide: false)`. A Livewire component shown below the layout's own panels in every layout,
  half the width on large screens unless `wide`. Core passes it nothing: take the staff member from
  `auth()->user()`, `use AuthorizesEveryRequest` and check your permission again. It loads with the dashboard, so keep
  it quick (your own database; use `#[Lazy]` for anything slower). A `$visible` closure that throws leaves the panel
  out and is reported.
- **A column on the customers list (core 0.1.30):** `app(CustomerColumns::class)->register('pkg-thing', fn () =>
  __('Thing'), fn (User $user): bool => ..., fn (Collection $accounts): array => ..., 50)`. The last closure gets the
  page's customers at once (at most 50) and returns a cell per account id: a string, or `['text' => ..., 'color' =>
  'green']` for a badge (green, red, amber, blue or zinc). Make one query for the whole page, not one per customer.
  Columns show after NAS; a closure that throws gives empty cells and is reported.
- **Files:** `<x-ui.file-upload wire:model="..." />` for uploads (Livewire; at most 10 MB, the server's limit). Keep
  files on the `addons` disk under your own directory (`Storage::disk('addons')->put('documents/...')`), list that
  directory in `extra.ispgrid.paths` (e.g. `"paths": ["documents"]`: lowercase letters, digits, `_` or `-`), and
  send a file only from your own route, after your permission check, with
  `PrivateFile::response($path, $downloadName, inline: true)`: pictures and PDFs open in the browser, anything else
  downloads. A file you keep encrypted: decrypt it and send the bytes with
  `PrivateFile::contentResponse($contents, $downloadName, inline: true)`, same rules (core 0.1.2: check with
  `method_exists(PrivateFile::class, 'contentResponse')`). The nightly backup keeps each listed directory (`files-<path>-<stamp>.tgz`), and `--delete-data`
  removes it.
- **What it must not do:** write `radcheck`, `radreply`, `radusergroup`, `radacct` or any other `rad*` table.
  Anything FreeRADIUS must do differently is a core change.
- **Its own database:** name it `ispgrid_` and then lowercase letters, digits or `_` (the panel's database user can
  create only those, and the nightly backup dumps every one), create it in a migration, and list it in
  `extra.ispgrid.databases`, e.g. `"databases": ["ispgrid_ipdr"]`. Keep the migrations in `database/migrations`.
  The installer refuses a database or path that another add-on lists. When the add-on is removed, its data is kept;
  `sudo ispgrid addon remove vendor/pkg --delete-data` drops the listed databases, deletes the listed paths and
  removes its migrations from core's `migrations` table, so installing it again starts fresh.
- **Permissions:** register the box in the provider and insert its `permissions` row (guard `web`) in a migration.
  Its `implies` names the box it needs to be useful (usually a view box); ticking it on Roles ticks that box too,
  down the whole chain from core 0.1.2 (one step on older cores).
- **Strings:** `__()` everywhere, and a `lang/hi.json` loaded with `loadJsonTranslationsFrom()`.
- **Develop locally:** in the core checkout, `composer config repositories.my-addon path ../path/to/addon` and
  `composer require vendor/pkg:@dev`. Do not commit the changed `composer.json` and `composer.lock`.
- **Test:** `ISPGRID_ADDONS=on php vendor/bin/pest --test-directory=vendor/vendor/pkg/tests vendor/vendor/pkg/tests`.
  Core's own tests run with add-ons off.
- **Install on a server:** `sudo ispgrid addon add vendor/pkg` (core 0.1.3 or newer). A branch, or an add-on that is
  not listed yet: `sudo ispgrid addon add vendor/pkg@dev-BRANCH --allow-unlisted` (it warns that the code was not
  reviewed). On older cores: `sudo /opt/ispgrid/deploy/install.sh --addon=vendor/pkg`.
- **A private add-on (core 0.1.31):** ship it as a zip file, so the server needs no access to its repository. Write
  the release's `"version": "0.1.0"` in `composer.json` (Composer reads a zip's version from there), tag it, and make
  the zip with `git archive --format=zip -o vendor-pkg-0.1.0.zip v0.1.0`. On the server:
  `sudo ispgrid addon add vendor-pkg-0.1.0.zip --allow-unlisted`. The installer keeps the zip in
  `/etc/ispgrid/addon-zips` (in the nightly backup) and installs it from there on every upgrade. A newer zip, added
  the same way, updates it; `sudo ispgrid addon update` leaves it alone.
- **List your add-on:** servers install only add-ons in the [ISPGrid add-on list](https://github.com/ispgrid/addons).
  Tag a release, then open a pull request there with `php bin/add-version vendor/pkg vX.Y.Z`. Its CI checks that
  `require` lists only `php` and the license is MIT, BSD, Apache-2.0 or ISC; then the code is reviewed before it is
  merged. Every new version comes in the same way, and a listed tag must never move.
