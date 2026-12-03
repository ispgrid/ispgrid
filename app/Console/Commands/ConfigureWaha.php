<?php

namespace App\Console\Commands;

use App\Models\NotificationProvider;
use App\Notifications\Providers\WahaWhatsApp;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('waha:configure
    {--url= : The WAHA address, e.g. http://127.0.0.1:3000}
    {--key-file= : The WAHA env file holding WAHA_API_KEY, or - to read it from standard input}')]
#[Description('Save a WAHA installed on this server in the WAHA provider (sudo ispgrid waha install runs this)')]
class ConfigureWaha extends Command
{
    public function handle(): int
    {
        $url = $this->input()->string('url')->toString();
        $file = $this->input()->string('key-file')->toString();

        if (filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            $this->error('--url must be an http(s) address.');

            return self::FAILURE;
        }

        $contents = $file === '-' ? (string) stream_get_contents(STDIN) : (is_readable($file) ? (string) file_get_contents($file) : '');
        $key = self::key($contents);

        if ($key === null) {
            $this->error('No WAHA_API_KEY in '.($file === '-' ? 'the input' : $file).'.');

            return self::FAILURE;
        }

        $config = NotificationProvider::query()->firstOrNew(['provider' => WahaWhatsApp::key()]);
        $config->fill([
            'enabled' => (bool) $config->enabled,
            'settings' => [...($config->settings ?? []), 'base_url' => $url, 'api_key' => $key, 'session' => 'default'],
        ])->save();

        $this->info('WAHA saved. Tick the risk box under Notifications, Providers to switch it on.');

        return self::SUCCESS;
    }

    /**
     * The key from env-file lines (WAHA_API_KEY=...), or a bare key on its own.
     */
    private static function key(string $contents): ?string
    {
        foreach (preg_split('/\R/', trim($contents)) ?: [] as $line) {
            $value = str_starts_with($line, 'WAHA_API_KEY=') ? substr($line, 13) : (str_contains($line, '=') || str_starts_with($line, '#') ? '' : $line);

            if (preg_match('/^[A-Za-z0-9]{16,200}$/', trim($value)) === 1) {
                return trim($value);
            }
        }

        return null;
    }
}
