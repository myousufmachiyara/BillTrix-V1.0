<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * One BillTrix alert (due cheque, low stock, …), stored for the bell. Text is kept as translation
 * keys + values and shown in each reader's language; `key` stops the same alert twice in a day.
 */
class Alert extends Notification
{
    use Queueable;

    public const KINDS = [
        'cheque_received_due' => ['Received cheque due', 'fa-money-check', 'info'],
        'cheque_issued_due' => ['Issued cheque due', 'fa-money-check-alt', 'warning'],
        'bank_short' => ['Bank balance short', 'fa-university', 'danger'],
        'cheque_status' => ['Cheque cleared / bounced', 'fa-check-double', 'success'],
        'low_stock' => ['Low stock', 'fa-box-open', 'warning'],
        'batch_expiring' => ['Batch expiring', 'fa-hourglass-half', 'warning'],
        'credit_limit' => ['Credit limit exceeded', 'fa-hand-holding-usd', 'danger'],
    ];

    /**
     * @param  array{0:string,1?:array}  $title  translation key + values
     * @param  array{0:string,1?:array}  $body
     */
    public function __construct(
        public string $kind,
        public array $title,
        public array $body,
        public ?string $url,
        public string $key,
        public ?string $level = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'title' => $this->title,
            'body' => $this->body,
            'url' => $this->url,
            'key' => $this->key,
            'level' => $this->level ?? (self::KINDS[$this->kind][2] ?? 'info'),
        ];
    }

    /** Title and text in the current language, from a stored notification's data. */
    public static function text(array $data): array
    {
        $t = fn ($v) => is_array($v) ? __($v[0], self::localise($v[1] ?? [])) : (string) $v;

        return [$t($data['title'] ?? ''), $t($data['body'] ?? '')];
    }

    public static function icon(array $data): string
    {
        return self::KINDS[$data['kind'] ?? '']['1'] ?? 'fa-bell';
    }

    /** Values that are themselves translation keys are marked with a leading "~". */
    private static function localise(array $values): array
    {
        return array_map(fn ($v) => is_string($v) && str_starts_with($v, '~') ? __(substr($v, 1)) : $v, $values);
    }
}
