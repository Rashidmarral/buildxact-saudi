<?php

namespace App\Support;

/**
 * The kinds of alert a user can choose how to receive. Each notification
 * names its category; unknown or missing ones fall under "general".
 */
class NotificationCategory
{
    public const APPROVALS = 'approvals';

    public const SALES = 'sales';

    public const ALERTS = 'alerts';

    public const REMINDERS = 'reminders';

    public const SUPPORT = 'support';

    public const TEAM = 'team';

    public const GENERAL = 'general';

    /** key => [label, help] */
    public static function all(): array
    {
        return [
            self::APPROVALS => [__('Approvals'), __('Documents waiting for your approval, and decisions on yours.')],
            self::SALES => [__('Sales activity'), __('Payments received and quotations accepted, declined or expired.')],
            self::ALERTS => [__('Alerts'), __('Low stock, failed ZATCA syncs, failed webhooks, budget overruns and similar problems.')],
            self::REMINDERS => [__('Reminders'), __('Bills falling due, draft bills to review and revaluations that are due.')],
            self::SUPPORT => [__('Support'), __('Replies and status changes on your support tickets.')],
            self::TEAM => [__('Team'), __('New members joining your company, and notes that mention you.')],
            self::GENERAL => [__('Everything else'), __('Other account and billing notices.')],
        ];
    }

    public static function keys(): array
    {
        return array_keys(self::all());
    }

    public static function normalize(?string $category): string
    {
        return in_array($category, self::keys(), true) ? $category : self::GENERAL;
    }
}
