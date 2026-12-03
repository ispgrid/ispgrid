<?php

use App\Livewire\Concerns\AuthorizesEveryRequest;
use App\Support\Setup\FirstRunSetup;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Install WAHA')] class extends Component
{
    use AuthorizesEveryRequest;

    /** The operator read the risks and needs and agrees: only then are the commands shown. */
    public bool $agreed = false;

    /** The address the WAHA server sees the panel connect from: its firewall lets only this one in. */
    public string $panelIp = '';

    public function mount(): void
    {
        $this->authorizeAccess();
        $this->panelIp = FirstRunSetup::radiusIp() ?? '';
    }

    /**
     * Who may use this page: checked when it opens and on every later request (AuthorizesEveryRequest).
     */
    protected function authorizeAccess(): void
    {
        $this->authorize('manage-notification-providers');
    }

    /**
     * The commands, only once the operator agreed. The script comes from this ISPGrid version's tag.
     *
     * @return ?array{local: string, remote: string}
     */
    #[Computed]
    public function commands(): ?array
    {
        if (! $this->agreed) {
            return null;
        }

        $version = (string) config('ispgrid.version', 'dev');
        $ref = $version === 'dev' || $version === '' ? 'master' : (str_starts_with($version, 'v') ? $version : 'v'.$version);
        $ip = filter_var(trim($this->panelIp), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false ? 'PANEL_IP' : trim($this->panelIp);

        return [
            'local' => 'sudo ispgrid waha install',
            'remote' => "curl -fsSL https://raw.githubusercontent.com/ispgrid/ispgrid/{$ref}/deploy/waha/install.sh | sudo bash -s -- --panel-ip {$ip}",
        ];
    }
};
