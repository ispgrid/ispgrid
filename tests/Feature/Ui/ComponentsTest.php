<?php

it('links the input label to its field and shows the field error', function () {
    $this->withViewErrors(['email' => 'Enter a valid email address.'])
        ->blade('<x-ui.input name="email" label="Email" />')
        ->assertSee('<label for="field-email"', false)
        ->assertSee('id="field-email"', false)
        ->assertSee('aria-invalid="true"', false)
        ->assertSee('Enter a valid email address.');
});

it('takes the field name from wire:model', function () {
    $this->withViewErrors(['form.name' => 'Name is required.'])
        ->blade('<x-ui.input wire:model="form.name" label="Name" />')
        ->assertSee('id="field-form-name"', false)
        ->assertSee('Name is required.');
});

it('renders a button with an href as a link', function () {
    $this->blade('<x-ui.button href="/staff">Staff</x-ui.button>')
        ->assertSee('<a href="/staff"', false)
        ->assertDontSee('<button', false);
});

it('only submits forms from buttons that ask for it', function () {
    $this->blade('<x-ui.button>Cancel</x-ui.button>')->assertSee('type="button"', false);
    $this->blade('<x-ui.button type="submit">Save</x-ui.button>')->assertSee('type="submit"', false);
});

it('marks the selected option', function () {
    $this->blade(
        '<x-ui.select name="expiry_mode" label="Expiry" :options="$options" selected="midnight" />',
        ['options' => ['exact' => 'Exact time', 'midnight' => 'Midnight']],
    )->assertSee('<option value="midnight" selected', false)
        ->assertDontSee('<option value="exact" selected', false);
});

it('opens a modal only for its own name', function () {
    $this->blade('<x-ui.modal name="add-staff">Body</x-ui.modal>')
        ->assertSee("name: 'add-staff'", false)
        ->assertSee('Body');
});

it('keeps a danger toast until it is dismissed', function () {
    $this->blade('<x-ui.toast />')
        ->assertSee("if (toast.variant !== 'danger')", false)
        ->assertSee('aria-label="Dismiss"', false);
});

it('shows a toast the previous page left in the session', function () {
    $this->withSession(['toast' => 'Plan saved.'])
        ->blade('<x-ui.toast />')
        ->assertSee("x-init=\"add('Plan saved.')\"", false);
});

it('marks only the tabs that hold an error', function () {
    $view = $this->blade(
        '<x-ui.tabs :tabs="$tabs" :invalid="[\'speed\']">Body</x-ui.tabs>',
        ['tabs' => ['general' => 'General', 'speed' => 'Speed']],
    );

    $view->assertSeeInOrder(['General', 'Speed', '(has errors)']);
    expect(substr_count((string) $view, '(has errors)'))->toBe(1);
});

it('marks a tab that needs attention, unless it also holds an error', function () {
    $view = $this->blade(
        '<x-ui.tabs :tabs="$tabs" :invalid="[\'speed\']" :warning="[\'speed\', \'documents\']">Body</x-ui.tabs>',
        ['tabs' => ['general' => 'General', 'speed' => 'Speed', 'documents' => 'Documents']],
    );

    $view->assertSeeInOrder(['Speed', '(has errors)', 'Documents', '(needs attention)']);
    expect(substr_count((string) $view, '(needs attention)'))->toBe(1);
});

it('renders the file upload with its label, accepted types and the field error', function () {
    $this->withViewErrors(['addonTabs.documents.file' => 'The file may not be greater than 10240 kilobytes.'])
        ->blade('<x-ui.file-upload wire:model="addonTabs.documents.file" label="Aadhaar" accept="image/*,.pdf" description="A photo or a PDF" />')
        ->assertSee('<label for="field-addonTabs-documents-file"', false)
        ->assertSee('type="file"', false)
        ->assertSee('accept="image/*,.pdf"', false)
        ->assertSee('wire:model="addonTabs.documents.file"', false)
        ->assertSee('A photo or a PDF')
        ->assertSee('aria-invalid="true"', false)
        ->assertSee('The file may not be greater than 10240 kilobytes.')
        ->assertSee('livewire-upload-progress', false);
});

it('takes uploads no larger than the server accepts and never previews SVG', function () {
    expect(config('livewire.temporary_file_upload.rules'))->toBe(['required', 'file', 'max:10000'])
        ->and(config('livewire.temporary_file_upload.preview_mimes'))->not->toContain('svg');
});

it('folds a menu group away unless one of its pages is open', function () {
    $this->blade('<x-ui.nav-group name="network" heading="Network" collapsible>Links</x-ui.nav-group>')
        ->assertSee("x-data=\"navGroup('network', false)\"", false)
        ->assertSee('aria-expanded="false"', false)
        ->assertSee('x-cloak', false);

    $this->blade('<x-ui.nav-group name="network" heading="Network" collapsible :active="true">Links</x-ui.nav-group>')
        ->assertSee("x-data=\"navGroup('network', true)\"", false)
        ->assertSee('aria-expanded="true"', false)
        ->assertDontSee('x-cloak', false);
});

it('marks the label of a required field with an asterisk', function (string $component) {
    $this->blade("<x-ui.{$component} name=\"fullname\" label=\"Full name\" required />")
        ->assertSee('Full name<span class="text-red-600 dark:text-red-400" aria-hidden="true"> *</span>', false);

    $this->blade("<x-ui.{$component} name=\"company\" label=\"Company\" :required=\"false\" />")
        ->assertDontSee('aria-hidden="true"> *</span>', false);
})->with(['input', 'select', 'textarea']);

it('keeps English-only, phone, email and number fields left to right in right-to-left pages', function (string $blade) {
    $this->blade($blade)->assertSee('dir="ltr"', false);
})->with([
    'English only' => '<x-ui.input name="username" label="Username" english />',
    'phone' => '<x-ui.input name="mobile" label="Mobile" type="tel" />',
    'email' => '<x-ui.input name="email" label="Email" type="email" />',
    'number' => '<x-ui.input name="limit" label="Limit" type="number" />',
]);

it('lets plain text fields follow the page direction', function () {
    $this->blade('<x-ui.input name="company" label="Company" />')->assertDontSee('dir="ltr"', false);
});

it('mirrors only the icons that point a reading direction in right-to-left pages', function () {
    $this->blade('<x-ui.icon name="arrow-uturn-left" />')->assertSee('rtl:-scale-x-100', false);
    $this->blade('<x-ui.icon name="home" />')->assertDontSee('rtl:-scale-x-100', false);
});

it('keeps an English-only field in English and warns while non-English text is typed', function () {
    $this->blade('<x-ui.input name="username" label="Username" english />')
        ->assertSee('lang="en"', false)
        ->assertSee('spellcheck="false"', false)
        ->assertSee('x-on:input="notEnglish =', false)
        ->assertSee('Only English letters, digits and symbols: FreeRADIUS cannot read other characters.');

    $this->blade('<x-ui.input name="company" label="Company" />')
        ->assertDontSee('lang="en"', false)
        ->assertDontSee('notEnglish', false);
});

it('warns under a field that prints on invoices while it holds letters from another script', function (string $component) {
    $this->blade("<x-ui.{$component} wire:model=\"lines.0.description\" label=\"Description\" printed />")
        ->assertSee('x-show="/(?!\p{Script=Latin})\p{L}/u.test(String($wire.$get(\'lines.0.description\')', false)
        ->assertSee('Invoices print English letters only. Write this in English letters.');

    $this->blade("<x-ui.{$component} wire:model=\"notes\" label=\"Notes\" />")
        ->assertDontSee('Invoices print English letters only.');
})->with(['input', 'textarea']);

it('renders the wide modal with a fixed header and footer and a scrolling body', function () {
    $this->blade('<x-ui.modal name="t" width="wide"><x-slot:header>Head</x-slot:header>Body<x-slot:footer>Foot</x-slot:footer></x-ui.modal>')
        ->assertSee('max-w-[55rem]', false)
        ->assertSee('max-h-[calc(100dvh-2rem)]', false)
        ->assertSee('overflow-y-auto', false)
        ->assertSee('Head')
        ->assertSee('Foot');
});

it('keeps small modals without slots as they were', function () {
    $this->blade('<x-ui.modal name="t" width="sm">Body</x-ui.modal>')
        ->assertSee('max-w-sm', false)
        ->assertSee('p-6', false)
        ->assertDontSee('max-h-[calc(100dvh-2rem)]', false);
});

it('keeps the plain modal panel when only a header is given', function () {
    $this->blade('<x-ui.modal name="t"><x-slot:header>Head</x-slot:header>Body</x-ui.modal>')
        ->assertSee('Head')
        ->assertSee('Body')
        ->assertSee('p-6', false)
        ->assertDontSee('max-h-[calc(100dvh-2rem)]', false)
        ->assertDontSee('flex-col', false);
});
