<?php

use App\Enums\AccountStatus;
use App\Enums\NotificationChannel;
use App\Enums\NotificationStatus;
use App\Enums\ServiceType;
use App\Livewire\Concerns\AuthorizesEveryRequest;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\NotificationProvider;
use App\Models\NotificationRule;
use App\Models\Plan;
use App\Notifications\Contracts\SendsFiles;
use App\Notifications\Contracts\SendsRuleText;
use App\Notifications\MessageDocuments;
use App\Notifications\NotificationRegistry;
use App\Notifications\Notifier;
use App\Notifications\PhoneNumber;
use App\Notifications\Placeholders;
use App\Notifications\Providers\Msg91Sms;
use App\Notifications\RulePresets;
use App\Notifications\SettingField;
use App\Notifications\Triggers\PppoePassword;
use App\Notifications\Triggers\SelfcareLogin;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Notification rule')] class extends Component
{
    use AuthorizesEveryRequest, ShowsToasts;

    #[Locked]
    public ?int $ruleId = null;

    /**
     * The common rule a new rule starts from (RulePresets), or '' for a blank one.
     */
    public string $preset = '';

    public string $name = '';

    public string $trigger = 'before_expiry';

    /** @var array<string, string> */
    public array $triggerSettings = ['days' => '3'];

    public string $provider = '';

    /** @var array<string, string> */
    public array $template = [];

    /** @var list<string> */
    public array $values = [];

    public string $approved_text = '';

    /**
     * Up to two more wordings, for a provider that sends the rule's own text: each message picks one at random.
     *
     * @var list<string>
     */
    public array $otherTexts = ['', ''];

    /** Send the invoice or receipt PDF with the message (a provider that sends files, a trigger with a document). */
    public bool $attachDocument = true;

    /** @var list<string> */
    public array $plans = [];

    /** @var list<string> */
    public array $serviceTypes = [];

    /** @var list<string> */
    public array $statuses = [];

    public string $testNumber = '';

    public function mount(?int $rule = null): void
    {
        $this->authorizeAccess();
        if ($rule === null) {
            $this->provider = NotificationProvider::enabledKeys()[0] ?? '';
            $this->resetTemplate();

            return;
        }

        $model = NotificationRule::query()->findOrFail($rule);
        $this->ruleId = $model->id;
        $this->name = $model->name;
        $this->trigger = $model->trigger;
        $this->triggerSettings = array_map('strval', $model->trigger_settings ?? []);
        $this->provider = $model->provider;
        $this->template = array_map('strval', $model->template ?? []);
        $this->values = $model->values ?? [];
        $this->approved_text = (string) $model->approved_text;
        $this->otherTexts = array_pad(array_slice(array_map('strval', $model->other_texts ?? []), 0, 2), 2, '');
        $this->attachDocument = $model->attach_document;
        $this->plans = array_map('strval', $model->filters['plans'] ?? []);
        $this->serviceTypes = $model->filters['service_types'] ?? [];
        $this->statuses = array_map('strval', $model->filters['statuses'] ?? []);
    }

    /**
     * Who may use this page: checked when it opens and on every later request (AuthorizesEveryRequest).
     */
    protected function authorizeAccess(): void
    {
        $this->authorize('manage-notification-rules');
    }

    public function updatedTrigger(): void
    {
        $this->triggerSettings = [];

        foreach ($this->triggerFields as $field) {
            $this->triggerSettings[$field->name] = (string) ($field->min ?? '');
        }

        $this->dropValuesNotOffered();
    }

    /**
     * Fills the form from a common rule: name, trigger, when, values and the suggested text. The provider template
     * stays for staff to pick.
     */
    public function updatedPreset(): void
    {
        $preset = RulePresets::all()[$this->preset] ?? null;

        if ($this->ruleId !== null || $preset === null) {
            return;
        }

        $this->name = $preset['name'];
        $this->trigger = $preset['trigger'];
        $this->triggerSettings = $preset['settings'];
        $this->values = $preset['values'];
        $this->approved_text = $preset['text'];
        unset($this->triggerFields, $this->placeholderOptions);
        $this->dropValuesNotOffered();
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function presetOptions(): array
    {
        return array_map(fn (array $preset): string => $preset['label'], RulePresets::all());
    }

    public function updatedProvider(): void
    {
        $this->resetTemplate();
        $this->dropValuesNotOffered();
    }

    public function addValue(): void
    {
        $this->values[] = array_key_first($this->placeholderOptions) ?? 'customer_name';
    }

    public function removeValue(int $index): void
    {
        unset($this->values[$index]);
        $this->values = array_values($this->values);
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function triggerOptions(): array
    {
        return collect($this->registry()->triggers())->map(fn (string $class): string => $class::label())->all();
    }

    /**
     * @return list<SettingField>
     */
    #[Computed]
    public function triggerFields(): array
    {
        $class = $this->registry()->triggers()[$this->trigger] ?? null;

        return $class === null ? [] : $class::settingFields();
    }

    /**
     * The providers switched on, plus this rule's own when it was switched off since.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function providerOptions(): array
    {
        $keys = array_unique([...NotificationProvider::enabledKeys(), ...($this->ruleId === null ? [] : [$this->provider])]);
        $options = [];

        foreach ($keys as $key) {
            $class = $this->registry()->providerClass($key);

            if ($class !== null) {
                $options[$key] = $class::label();
            }
        }

        return $options;
    }

    /**
     * @return list<SettingField>
     */
    #[Computed]
    public function templateFields(): array
    {
        $class = $this->registry()->providerClass($this->provider);

        return $class === null ? [] : $class::templateFields();
    }

    /**
     * The values the trigger can fill; a WhatsApp-only value (a whole link) only with a WhatsApp provider.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function placeholderOptions(): array
    {
        $class = $this->registry()->triggers()[$this->trigger] ?? null;

        if ($class === null) {
            return [];
        }

        $keys = $class::placeholders();
        $provider = $this->registry()->providerClass($this->provider);

        if ($provider === null || $provider::channel() !== NotificationChannel::WhatsApp) {
            $keys = array_diff($keys, Placeholders::WHATSAPP_ONLY);
        }

        return array_intersect_key(Placeholders::labels(), array_flip($keys));
    }

    /**
     * The "Selfcare login" and "PPPoE password" triggers, whose messages carry a new password.
     */
    #[Computed]
    public function sendsPassword(): bool
    {
        return $this->passwordValue !== null;
    }

    /**
     * Whether the picked provider has no templates and sends the rule's own text (WAHA).
     */
    #[Computed]
    public function sendsRuleText(): bool
    {
        return is_subclass_of((string) $this->registry()->providerClass($this->provider), SendsRuleText::class);
    }

    /**
     * The attach box's label, when the provider sends files and the trigger has a document; else null.
     */
    #[Computed]
    public function attachLabel(): ?string
    {
        if (! is_subclass_of((string) $this->registry()->providerClass($this->provider), SendsFiles::class)) {
            return null;
        }

        return match (MessageDocuments::documentFor($this->trigger)) {
            'invoice' => __('Attach the invoice PDF'),
            'receipt' => __('Attach the receipt PDF'),
            default => null,
        };
    }

    /**
     * Whether the picked provider sends through DLT-registered templates (MSG91 SMS).
     */
    #[Computed]
    public function usesDltTemplates(): bool
    {
        return $this->provider === Msg91Sms::key();
    }

    /**
     * The value that carries the new password of this trigger, if it sends one.
     */
    #[Computed]
    public function passwordValue(): ?string
    {
        return match ($this->trigger) {
            SelfcareLogin::key() => 'selfcare_password',
            PppoePassword::key() => 'pppoe_password',
            default => null,
        };
    }

    /**
     * The address a DLT template writes before the pay code, while the trigger offers it.
     */
    #[Computed]
    public function payCodeAddress(): ?string
    {
        return array_key_exists('pay_code', $this->placeholderOptions) ? url('p').'/' : null;
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function planOptions(): array
    {
        return Plan::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function serviceTypeOptions(): array
    {
        return collect(ServiceType::cases())->mapWithKeys(fn (ServiceType $type): array => [$type->value => $type->label()])->all();
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function statusOptions(): array
    {
        return collect(AccountStatus::cases())->mapWithKeys(fn (AccountStatus $status): array => [$status->value => $status->label()])->all();
    }

    /**
     * The approved text filled in for the first customer with a plan and an expiry, else the values one per line.
     */
    #[Computed]
    public function preview(): string
    {
        $values = $this->sampleValues();

        return Placeholders::preview($this->approved_text, $values)
            ?? collect($values)->map(fn (string $value, int $index): string => '{'.($index + 1).'} '.$value)->implode("\n");
    }

    /**
     * The other wordings filled in the same way, so a mistake in one shows before a customer gets it.
     *
     * @return list<string>
     */
    #[Computed]
    public function otherPreviews(): array
    {
        if (! $this->sendsRuleText) {
            return [];
        }

        $values = $this->sampleValues();

        return array_values(array_map(
            fn (string $text): string => (string) Placeholders::preview($text, $values),
            array_filter(array_map('trim', $this->otherTexts), fn (string $text): bool => $text !== ''),
        ));
    }

    /**
     * The chosen values for the first customer with a plan and an expiry.
     *
     * @return list<string>
     */
    private function sampleValues(): array
    {
        return app(Placeholders::class)->values(
            array_values(array_filter($this->values, fn (string $key): bool => array_key_exists($key, Placeholders::labels()))),
            Notifier::sample(),
            null,
            CarbonImmutable::now(),
            maxLength: Placeholders::maxLengthFor($this->registry()->providerClass($this->provider)),
        )['values'];
    }

    public function save(): void
    {
        $this->authorize('manage-notification-rules');
        $this->validate($this->rules(), attributes: $this->attributeNames());

        $data = [
            'name' => trim($this->name),
            'trigger' => $this->trigger,
            'trigger_settings' => collect($this->triggerFields)->mapWithKeys(fn (SettingField $field): array => [
                $field->name => $field->type === 'number' ? (int) $this->triggerSettings[$field->name] : (string) $this->triggerSettings[$field->name],
            ])->all(),
            'filters' => [
                'plans' => array_map('intval', $this->plans),
                'service_types' => array_values($this->serviceTypes),
                'statuses' => array_map('intval', $this->statuses),
            ],
            'provider' => $this->provider,
            'template' => collect($this->templateFields)->mapWithKeys(fn (SettingField $field): array => [$field->name => trim((string) ($this->template[$field->name] ?? ''))])->all(),
            'values' => array_values($this->values),
            'approved_text' => $this->approved_text === '' ? null : $this->approved_text,
            'other_texts' => $this->sendsRuleText ? (array_values(array_filter(array_map('trim', $this->otherTexts), fn (string $text): bool => $text !== '')) ?: null) : null,
            'attach_document' => $this->attachDocument,
        ];

        if ($this->ruleId === null) {
            NotificationRule::query()->create($data);
        } else {
            NotificationRule::query()->findOrFail($this->ruleId)->update($data);
        }

        session()->flash('toast', __('Rule saved.'));
        $this->redirectRoute('notification-rules.index', navigate: true);
    }

    public function sendTest(Notifier $notifier): void
    {
        $this->authorize('manage-notification-rules');

        if ($this->ruleId === null) {
            $this->toast(__('Save the rule first.'), 'danger');

            return;
        }

        $this->validate(['testNumber' => ['required', 'string', 'max:20']], attributes: ['testNumber' => __('number')]);
        $to = PhoneNumber::fromSettings($this->testNumber);

        if ($to === null) {
            $this->addError('testNumber', __('Enter a mobile number.'));

            return;
        }

        $rule = NotificationRule::query()->findOrFail($this->ruleId);

        if (! in_array($rule->provider, NotificationProvider::enabledKeys(), true)) {
            $this->toast(__('Switch the provider on first, under Providers.'), 'danger');

            return;
        }

        $log = $notifier->sendTest($rule, $to);

        match ($log->status) {
            NotificationStatus::Sent => $this->toast(MessageDocuments::missing($log) ? __('Test message sent. The PDF is attached on real messages.') : __('Test message sent.')),
            NotificationStatus::Failed => $this->toast($log->error ?? __('The test message failed.'), 'danger'),
            default => $this->toast(__('The provider is busy. The message will be tried again; see the message log.'), 'danger'),
        };
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:100', Rule::unique(NotificationRule::class, 'name')->withoutTrashed()->ignore($this->ruleId)],
            'trigger' => ['required', Rule::in(array_keys($this->registry()->triggers()))],
            'provider' => ['required', Rule::in(array_keys($this->providerOptions))],
            'values' => ['array', 'max:10', function (string $attribute, mixed $value, Closure $fail): void {
                if ($this->passwordValue === 'selfcare_password' && ! in_array('selfcare_password', (array) $value, true)) {
                    $fail(__('Add the selfcare password to the values, or the customer cannot log in.'));
                } elseif ($this->passwordValue === 'pppoe_password' && ! in_array('pppoe_password', (array) $value, true)) {
                    $fail(__('Add the PPPoE password to the values, or the customer cannot get online.'));
                }
            }],
            'values.*' => ['required', Rule::in(array_keys($this->placeholderOptions))],
            'approved_text' => [$this->sendsRuleText ? 'required' : 'nullable', 'string', 'max:1000', $this->wordingRule(...)],
            'otherTexts' => ['array', 'max:2'],
            'otherTexts.*' => ['nullable', 'string', 'max:1000', $this->wordingRule(...)],
            'attachDocument' => ['boolean'],
            'plans' => ['array'],
            'plans.*' => [Rule::exists(Plan::class, 'id')],
            'serviceTypes' => ['array'],
            'serviceTypes.*' => [Rule::in(array_keys($this->serviceTypeOptions))],
            'statuses' => ['array'],
            'statuses.*' => [Rule::in(array_map('strval', array_keys($this->statusOptions)))],
        ];

        foreach ($this->triggerFields as $field) {
            $rules["triggerSettings.{$field->name}"] = $field->rules();
        }

        foreach ($this->templateFields as $field) {
            $rules["template.{$field->name}"] = $field->rules();
        }

        return $rules;
    }

    /**
     * A provider that sends the rule's own text sends whichever wording it picks, as written: each one needs the
     * password's {n} when the trigger sends one, and only numbers the rule has values for.
     */
    private function wordingRule(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->sendsRuleText || trim((string) $value) === '') {
            return;
        }

        preg_match_all('/\{(\d+)\}/', (string) $value, $matches);
        $count = count($this->values);

        if (array_filter($matches[1], fn (string $number): bool => (int) $number < 1 || (int) $number > $count) !== []) {
            $fail(__('Use only {1} to {:count}: the rule has :count values.', ['count' => $count]));

            return;
        }

        $index = $this->passwordValue === null ? false : array_search($this->passwordValue, $this->values, true);

        if ($index !== false && ! in_array((string) ($index + 1), $matches[1], true)) {
            $fail(__('Put the password ({:number}) in this text, or the customer gets no password.', ['number' => $index + 1]));
        }
    }

    /**
     * @return array<string, string>
     */
    private function attributeNames(): array
    {
        $names = ['values.*' => __('value'), 'approved_text' => $this->sendsRuleText ? __('message text') : __('approved text'), 'otherTexts.*' => __('other wording')];

        foreach ([...$this->triggerFields, ...$this->templateFields] as $field) {
            $names["triggerSettings.{$field->name}"] = $field->label;
            $names["template.{$field->name}"] = $field->label;
        }

        return $names;
    }

    private function dropValuesNotOffered(): void
    {
        $offered = array_keys($this->placeholderOptions);
        $this->values = array_values(array_filter($this->values, fn (string $key): bool => in_array($key, $offered, true)));
    }

    private function resetTemplate(): void
    {
        $this->template = [];

        foreach ($this->templateFields as $field) {
            $this->template[$field->name] = '';
        }
    }

    private function registry(): NotificationRegistry
    {
        return app(NotificationRegistry::class);
    }
};
