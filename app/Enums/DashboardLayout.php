<?php

namespace App\Enums;

use App\Models\AppSetting;
use App\Models\User;

/**
 * How the dashboard is laid out. App settings holds the default; each staff member may pick their own on Appearance.
 * A stored value that is no longer a layout falls back to the next choice, so the dashboard always opens.
 */
enum DashboardLayout: string
{
    case Command = 'command';
    case Inbox = 'inbox';
    case Money = 'money';
    case Renewals = 'renewals';
    case Network = 'network';
    case Briefing = 'briefing';
    case Classic = 'classic';

    public const SETTING = 'dashboard.layout';

    public function label(): string
    {
        return match ($this) {
            self::Command => __('Command center'),
            self::Inbox => __('Action inbox'),
            self::Money => __('Money first'),
            self::Renewals => __('Renewals radar'),
            self::Network => __('Network ops'),
            self::Briefing => __('Daily briefing'),
            self::Classic => __('Classic'),
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Command => __('Key figures, what needs attention and the money chart on one screen.'),
            self::Inbox => __('What needs doing today as a list of tasks.'),
            self::Money => __('Collections, invoices and dues first.'),
            self::Renewals => __('Who expires when, and who has no renewal set.'),
            self::Network => __('Who is online, the NAS and the IP ranges.'),
            self::Briefing => __('A short page to read: to-dos and today against yesterday.'),
            self::Classic => __('Every figure as a card, as before.'),
        };
    }

    /**
     * The app default: App settings, else the command center.
     */
    public static function default(): self
    {
        return self::tryFrom((string) AppSetting::valueOf(self::SETTING, '')) ?? self::Command;
    }

    /**
     * The layout this staff member sees: their own choice, else the app default.
     */
    public static function for(User $user): self
    {
        return self::tryFrom((string) $user->dashboard_layout) ?? self::default();
    }
}
