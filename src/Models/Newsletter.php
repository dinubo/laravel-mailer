<?php

namespace Dinubo\Mailer\Models;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Dinubo\Mailer\Event;
use Dinubo\Mailer\Jobs\SendNewsletter;
use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Placeholder;

class Newsletter extends Model
{
    use SoftDeletes;

    protected $table = 'mailer_newsletters';

    protected $fillable = [
        'segment',
        'event',
        'action',
        'category',
        'is_active',
        'daily_rate',
        'after_sec',
        'subject',
        'body',
    ];

    protected $casts = [];

    public function mails()
    {
        return $this->morphMany(Message::class, 'mailable');
    }

    public function getAfterAttribute()
    {
        if ($this->after_sec === null) {
            return '-';
        }

        if ($this->after_sec === 0) {
            return 'Immediately';
        }

        $days = floor($this->after_sec / (60 * 60 * 24));
        $hours = floor(($this->after_sec % (60 * 60 * 24)) / (60 * 60));
        $min = floor(($this->after_sec % (60 * 60)) / 60);
        $sec = floor($this->after_sec % 60);

        $string = '';

        if ($days) {
            $string .= ($string == '') ? '' : ' ';
            $string .= $days . ' day' . ($days == 1 ? '' : 's');
        }

        if ($hours) {
            $string .= ($string == '') ? '' : ' ';
            $string .= $hours . ' hour' . ($hours == 1 ? '' : 's');
        }

        if ($min) {
            $string .= ($string == '') ? '' : ' ';
            $string .= $min . ' min';
        }

        if ($sec) {
            $string .= ($string == '') ? '' : ' ';
            $string .= $sec . ' sec';
        }

        return $string;
    }

    public function message(Model $recipient, ?Contact $contact = null): Message
    {
        $contact = $contact ?? Contact::from(
            $recipient->email,
            $recipient
        );

        /** @var Message $message */
        $message = $contact->messages()->make([
            'category' => $this->category,
            'subject' => $this->subject,
            'is_transactional' => false,
        ]);

        $message->mailable()->associate($this);

        $message->receivable()->associate($recipient);

        return $message;
    }

    public function schedule(Model $recipient, ?Carbon $scheduleFor = null, ?Event $event = null, array $args = [])
    {
        if (! $recipient->email) {
            return;
        }

        $message = $this->message($recipient);

        if ($scheduleFor) {
            $message->schedule_for = $scheduleFor;
        }

        DB::transaction(function () use ($message) {
            $message->save();

            if ($message->schedule_for) {
                $message->scheduled();
            }
        });

        dispatch(new SendNewsletter($message, $event?->id, $args))
            ->afterCommit()
            ->delay($message->schedule_for);
    }

    public function allows(Model $recipient, ?Event $event = null): bool
    {
        $filter = Mailer::registeredFilter();

        if ($filter?->query && ! $recipient->newQuery()->whereKey($recipient->getKey())->where(fn (Builder $query) => ($filter->query)($query, $this, $event))->exists()) {
            return false;
        }

        return ! $filter?->collection || ($filter->collection)($recipient->newCollection([$recipient]), $this, $event)->isNotEmpty();
    }

    public function scheduleBy(Event $event, Model $recipient, array $args = [])
    {
        if (! $this->allows($recipient, $event)) {
            return;
        }

        $scheduleFor = $this->after_sec
            ? now()->addSeconds($this->after_sec)
            : null;

        $this->schedule($recipient, $scheduleFor, $event, $args);
    }

    /**
     * @return array<string, string>
     */
    public function buildPlaceholders(Model $recipient, ?Event $event = null, array $args = []): array
    {
        $action = $this->action ? (Mailer::registeredActions()[$this->action] ?? null) : null;

        $values = $action
            ? $this->fillPlaceholders([], $action->placeholders, $recipient, $action->process($recipient, $this))
            : [];

        $values = $event
            ? $this->fillPlaceholders($values, $event->placeholders, $recipient, $args)
            : $values;

        return $this->fillPlaceholders($values, Mailer::registeredPlaceholders(), $recipient);
    }

    /**
     * @return array<string, string>
     */
    public function samplePlaceholders(Model $recipient, bool $preview = false): array
    {
        $action = $this->action ? (Mailer::registeredActions()[$this->action] ?? null) : null;

        $event = $this->event ? (Mailer::registeredEvents()[$this->event] ?? null) : null;

        $values = $action
            ? $this->fillPlaceholders([], $action->placeholders, $recipient, fn () => $action->sample ? ($action->sample)($recipient, $this) : [], $preview)
            : [];

        $values = $event
            ? $this->fillPlaceholders($values, $event->placeholders, $recipient, fn () => $event->sample ? ($event->sample)($recipient) : [], $preview)
            : $values;

        return $this->fillPlaceholders($values, Mailer::registeredPlaceholders(), $recipient, [], $preview);
    }

    /**
     * @param array<string, string> $values
     * @param array<string, Placeholder> $placeholders
     * @param array<int, mixed>|Closure(): array<int, mixed> $args
     * @return array<string, string>
     */
    protected function fillPlaceholders(array $values, array $placeholders, Model $recipient, array|Closure $args = [], bool $preview = false): array
    {
        $needed = array_filter(array_diff_key($placeholders, $values), function (Placeholder $placeholder) {
            $token = '{{' . $placeholder->id . '}}';

            return str_contains($this->subject, $token) || str_contains($this->body, $token);
        });

        if (! $needed) {
            return $values;
        }

        $args = value($args);

        return $values + array_map(fn (Placeholder $placeholder) => $placeholder->build($recipient, $args, $preview), $needed);
    }

    /**
     * @return array{subject: string, html: string}
     */
    public function preview(?Model $user): array
    {
        $model = config('mailer.recipient_model');

        $recipient = $user instanceof $model ? $user : new $model;

        return (new Message)->setMailable($this)->setReceivable($recipient)->preview();
    }

    public static function statistics(?Builder $query = null, ?string $from = null, ?string $to = null)
    {
        if ($query == null) {
            $query = Message::query();
        }

        $window = 21;

        if ($from && $to) {
            $start_date = Carbon::parse($from)->startOfDay();
            $end_date = Carbon::parse($to)->startOfDay();

            if ($end_date->lessThan($start_date)) {
                [$start_date, $end_date] = [$end_date, $start_date];
            }
        } elseif ($from) {
            $start_date = Carbon::parse($from)->startOfDay();
            $end_date = $start_date->copy()->addDays($window - 1);
        } elseif ($to) {
            $end_date = Carbon::parse($to)->startOfDay();
            $start_date = $end_date->copy()->subDays($window - 1);
        } else {
            $end_date = today();
            $start_date = $end_date->copy()->subDays($window - 1);
        }

        $total_days = (int) $start_date->diffInDays($end_date) + 1;

        $range = [$start_date->toDateTimeString(), $end_date->copy()->endOfDay()->toDateTimeString()];

        $metrics = ['send', 'open', 'click', 'unsubscribe', 'bounce', 'drop', 'spam'];

        $labels = [];
        $date_index = [];

        for ($i = 0; $i < $total_days; $i++) {
            $date = $start_date->copy()->addDays($i)->toDateString();
            $labels[] = $date;
            $date_index[$date] = $i;
        }

        $bucket = 'CASE WHEN mailable_type = ? THEN mailable_id ELSE NULL END';
        $morph_class = (new static)->getMorphClass();

        $series = [];

        foreach ($metrics as $metric) {
            $column = $metric . '_at';

            $rows = (clone $query)
                ->whereBetween($column, $range)
                ->selectRaw("DATE($column) AS date, ($bucket) AS newsletter_id, COUNT(*) AS total", [$morph_class])
                ->groupByRaw('date, newsletter_id')
                ->get();

            foreach ($rows as $row) {
                if (! isset($date_index[$row->date])) {
                    continue;
                }

                $key = $row->newsletter_id === null ? 'other' : (string) $row->newsletter_id;

                if (! isset($series[$key])) {
                    $series[$key] = array_fill_keys($metrics, array_fill(0, $total_days, 0));
                }

                $series[$key][$metric][$date_index[$row->date]] = (int) $row->total;
            }
        }

        return [
            'labels' => $labels,
            'series' => $series,
        ];
    }

    public function getStatistics(?string $from = null, ?string $to = null)
    {
        return static::statistics($this->mails()->getQuery(), $from, $to);
    }
}
