<?php

namespace Dinubo\Mailer\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Dinubo\Mailer\Mail\Newsletter as MailNewsletter;
use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Traits\Uuid;

class Message extends Model
{
    use Uuid;

    protected $table = 'mailer_messages';

    const UPDATED_AT = null;

    protected $fillable = [
        'category',
        'is_transactional',
        'subject',
        'body',
        'message_id',
    ];

    protected $casts = [
        'is_transactional' => 'boolean',
        'links' => 'array',
        'schedule_for' => 'datetime',
        'send_at' => 'datetime',
        'open_at' => 'datetime',
        'click_at' => 'datetime',
        'unsubscribe_at' => 'datetime',
        'drop_at' => 'datetime',
        'bounce_at' => 'datetime',
        'is_hard_bounce' => 'boolean',
        'spam_at' => 'datetime',
    ];

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function logs()
    {
        return $this->hasMany(Log::class);
    }

    public function mailable()
    {
        return $this->morphTo();
    }

    public function receivable()
    {
        return $this->morphTo()->withTrashed();
    }

    public function refId(): string
    {
        return Mailer::toPlainId($this->uuid);
    }

    /**
     * @return array{subject: string, html: string}|null
     */
    public function preview(): ?array
    {
        $newsletter = $this->mailable_type === (new Newsletter)->getMorphClass()
            ? Newsletter::withTrashed()->find($this->mailable_id)
            : null;

        $type = Relation::getMorphedModel((string) $this->receivable_type) ?? $this->receivable_type;

        $recipient = $type && class_exists($type) ? $this->receivable : null;

        if (! $newsletter || ! $recipient) {
            return null;
        }

        $this->setRelation('mailable', $newsletter);

        $mail = new MailNewsletter($this, $newsletter->samplePlaceholders($recipient, true), true);

        return [
            'subject' => $mail->envelope()->subject,
            'html' => $mail->render(),
        ];
    }

    public function utmUrl(string $url): string
    {
        $type = $this->is_transactional ? 'transactional' : 'communication';

        if (! config('mailer.' . $type . '.enable_utm') || ! preg_match('#^(https?://|/(?!/))#i', $url)) {
            return $url;
        }

        $campaign = $this->category ?: ($this->mailable ? 'newsletter-' . $this->mailable->getKey() : null);

        $params = array_filter([
            'utm_source' => config('mailer.utm.source'),
            'utm_medium' => config('mailer.utm.medium'),
            'utm_campaign' => $campaign,
            'utm_content' => $this->mailable ? 'newsletter-' . $this->mailable->getKey() : null,
            'uid' => $this->contact?->uuid,
        ], fn ($value) => $value !== null && $value !== '');

        [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);

        parse_str(parse_url($base, PHP_URL_QUERY) ?? '', $existing);

        $query = http_build_query($existing + $params);

        return strtok($base, '?') . ($query ? '?' . $query : '') . ($fragment !== null ? '#' . $fragment : '');
    }

    public function setReceivable(?Model $receivable)
    {
        if ($receivable) {
            $this->receivable()->associate($receivable);
        }

        return $this;
    }

    public function setMailable(?Model $mailable)
    {
        if ($mailable) {
            $this->mailable()->associate($mailable);
        }

        return $this;
    }

    public function setCategory(?string $category)
    {
        $this->category = $category;

        return $this;
    }

    private function reportEvent($action)
    {
        $actions = [
            'open' => 'opened',
            'click' => 'clicked',
            'unsubscribe' => 'unsubscribed',
            'spam' => 'spamReported',
            'bounce' => 'bounced',
        ];

        $event = $actions[$action] ?? null;

        if (!$event) {
            return;
        }

        if ($this->receivable) {
            $this->receivable->fireModelEvent($event);
        }

        if ($this->mailable) {
            $this->mailable->fireModelEvent($event);
        }
    }

    private function mark($action, $options = [], bool $propagate = true): void
    {
        $attribute = $action . '_at';

        $allowMultiple = in_array($action, ['open', 'click']);

        if ($this->$attribute && ! $allowMultiple) {
            return;
        }

        $log = $this->logs()->create(array_merge([
            'category' => $this->category,
            'action' => $action,
            'ip_address' => request()->ip(),
            'offline' => in_array($action, ['send', 'spam', 'bounce', 'drop']),
        ], $options));

        if (!$this->$attribute) {
            $this->$attribute = $log->action_at;
            $this->save();
        }

        if (! $propagate) {
            return;
        }

        $this->reportEvent($action);

        $toContact = in_array($action, ['open', 'click', 'unsubscribe', 'spam', 'bounce']);

        if (!$toContact || $this->contact->$attribute) {
            return;
        }

        $this->contact->$attribute = $log->action_at;

        if ($action === 'click' && !$this->contact->ip_address) {
            $this->contact->ip_address = request()->ip();
        }

        $this->contact->save();
    }

    public function scheduled(): void
    {
        $this->logs()->create([
            'category' => $this->category,
            'action' => 'schedule',
            'ip_address' => request()->ip(),
            'offline' => true,
        ]);
    }

    public function sent($options = []): void
    {
        $this->mark('send', $options);
    }

    public function opened($options = []): void
    {
        $this->mark('open', $options);
    }

    public function clicked($link = null, $options = []): void
    {
        $this->mark('click', array_merge(['link' => $link], $options));
    }

    public function unsubscribe(?Carbon $at = null, $offline = false, $options = []): void
    {
        if ($at !== null) {
            $options['action_at'] = $at;
        }

        $this->mark('unsubscribe', array_merge(['offline' => $offline], $options));
    }

    public function spam(?Carbon $at = null, $options = []): void
    {
        if ($at !== null) {
            $options['action_at'] = $at;
        }

        $this->mark('spam', $options);
    }

    public function bounce(?Carbon $at = null, bool $hard = true, $options = []): void
    {
        if ($this->bounce_at && ! ($hard && $this->is_hard_bounce === false)) {
            return;
        }

        if ($at !== null) {
            $options['action_at'] = $at;
        }

        $this->bounce_at = null;
        $this->is_hard_bounce = $hard;

        $this->mark('bounce', $options, $hard);
    }

    public function drop($options = []): void
    {
        $this->mark('drop', $options);
    }
}
