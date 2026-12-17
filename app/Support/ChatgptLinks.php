<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Throwable;
use Webkul\Attribute\Repositories\AttributeRepository;
use Webkul\Attribute\Repositories\AttributeValueRepository;
use Webkul\Lead\Models\Lead;
use Webkul\Lead\Repositories\LeadRepository;

/**
 * The ChatGPT-Enterprise-SMB section's signup links: OpenAI's one-time ChatGPT Business
 * links, each given to one business. Used by the outreach API (import, summary) and by
 * the admin pages (the Signup links page, and the panel on a section lead).
 */
class ChatgptLinks
{
    public const SECTION = 'ChatGPT-Enterprise-SMB';

    public const TABLE = 'chatgpt_signup_links';

    /** In order: a link only ever moves forward. */
    public const STATUSES = ['unused', 'shared', 'redeemed'];

    /** The most links one import request may carry. */
    public const MAX_IMPORT = 1000;

    /** "https://www.chatgpt.com/p/ab12cd34" becomes "chatgpt.com/p/AB12CD34"; null if it isn't a signup link. */
    public static function normalizeUrl(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }

        $url = preg_replace('#^(https?://)?(www\.)?#i', '', trim($url));

        if (! preg_match('#^chatgpt\.com/p/([A-Za-z0-9]{8,32})/?$#i', (string) $url, $match)) {
            return null;
        }

        return 'chatgpt.com/p/'.strtoupper($match[1]);
    }

    /**
     * Upsert links by URL. A link never moves backwards (a redeemed link stays redeemed),
     * and a field already filled in is never overwritten.
     */
    public static function import(array $links, ?string $batch): array
    {
        $result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'skipped_urls' => []];
        $incoming = [];

        foreach ($links as $link) {
            $raw = is_array($link) && is_scalar($link['url'] ?? null) ? (string) $link['url'] : '';
            $url = self::normalizeUrl($raw);

            if (! $url) {
                $result['skipped']++;

                if (count($result['skipped_urls']) < 5) {
                    $result['skipped_urls'][] = mb_substr($raw, 0, 80);
                }

                continue;
            }

            $incoming[$url] = self::incoming($link, $batch);
        }

        if (! $incoming) {
            return $result;
        }

        $existing = DB::table(self::TABLE)->whereIn('url', array_keys($incoming))->get()->keyBy('url');
        $now = Carbon::now();

        foreach ($incoming as $url => $fields) {
            $row = $existing->get($url);

            if (! $row) {
                $inserted = DB::table(self::TABLE)->insertOrIgnore(array_merge($fields, [
                    'url' => $url,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));

                $result[$inserted ? 'created' : 'unchanged']++;

                continue;
            }

            $changes = self::forwardChanges($row, $fields);

            if (! $changes) {
                $result['unchanged']++;

                continue;
            }

            DB::table(self::TABLE)->where('id', $row->id)->update(array_merge($changes, ['updated_at' => $now]));

            $result['updated']++;
        }

        return $result;
    }

    /** Links by status, and the total. */
    public static function totals(): array
    {
        $counts = DB::table(self::TABLE)
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $totals = ['total' => 0];

        foreach (self::STATUSES as $status) {
            $totals[$status] = (int) ($counts[$status] ?? 0);
            $totals['total'] += $totals[$status];
        }

        return $totals;
    }

    /** The section's leads, the subscribed ones, and the seats those bought. */
    public static function sectionStats(): array
    {
        $stats = ['leads' => 0, 'subscribed_accounts' => 0, 'seats_bought' => 0];
        $pipelineId = self::pipelineId();

        if (! $pipelineId) {
            return $stats;
        }

        $stats['leads'] = DB::table('leads')->where('lead_pipeline_id', $pipelineId)->count();

        $subscribedIds = DB::table('leads')
            ->where('lead_pipeline_id', $pipelineId)
            ->where('lead_pipeline_stage_id', PipelineResolver::stageId($pipelineId, 'subscribed') ?? 0)
            ->pluck('id');

        $stats['subscribed_accounts'] = $subscribedIds->count();

        $seatsAttributeId = DB::table('attributes')
            ->where('entity_type', 'leads')
            ->where('code', 'seats_bought')
            ->value('id');

        if ($seatsAttributeId && $subscribedIds->isNotEmpty()) {
            $stats['seats_bought'] = (int) DB::table('attribute_values')
                ->where('entity_type', 'leads')
                ->where('attribute_id', $seatsAttributeId)
                ->whereIn('entity_id', $subscribedIds)
                ->pluck('text_value')
                ->sum(fn ($seats) => max(0, (int) $seats));
        }

        return $stats;
    }

    public static function pipelineId(): ?int
    {
        $id = DB::table('lead_pipelines')->where('name', self::SECTION)->value('id');

        return $id ? (int) $id : null;
    }

    /** Whether a lead belongs to the section: by its source, or by the board it sits on. */
    public static function isSectionLead(Lead $lead): bool
    {
        if (LeadSegment::forSource($lead->source?->name) === 'chatgpt') {
            return true;
        }

        $pipelineId = self::pipelineId();

        return $pipelineId !== null && (int) $lead->lead_pipeline_id === $pipelineId;
    }

    /** The link given to a lead, if any. */
    public static function forLead(int $leadId): ?object
    {
        return DB::table(self::TABLE)->where('lead_id', $leadId)->orderByDesc('id')->first();
    }

    public static function unusedCount(): int
    {
        return DB::table(self::TABLE)->where('status', 'unused')->count();
    }

    /**
     * Give the next unused link to a lead: shared today, tied to the lead, and the lead
     * moved forward to Signup link sent. One link per lead.
     *
     * Returns the link, or a message saying why none was given.
     */
    public static function giveNext(Lead $lead): object|string
    {
        $result = DB::transaction(function () use ($lead) {
            $given = DB::table(self::TABLE)->where('lead_id', $lead->id)->lockForUpdate()->first();

            if ($given) {
                return 'This lead already has a link.';
            }

            $link = DB::table(self::TABLE)
                ->where('status', 'unused')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $link) {
                return 'No unused links are left.';
            }

            DB::table(self::TABLE)->where('id', $link->id)->update([
                'status' => 'shared',
                'shared_at' => Carbon::today()->toDateString(),
                'lead_id' => $lead->id,
                'updated_at' => Carbon::now(),
            ]);

            return DB::table(self::TABLE)->where('id', $link->id)->first();
        });

        if (is_object($result)) {
            self::moveTo($lead, 'link_sent');
        }

        return $result;
    }

    /**
     * Mark a shared link redeemed. On a lead, also record the seats bought and move the
     * lead to Subscribed. Returns null, or a message saying why nothing changed.
     */
    public static function redeem(object $link, ?string $redeemedAt, ?int $seats): ?string
    {
        if ($link->status !== 'shared') {
            return 'Only a shared link can be marked redeemed.';
        }

        DB::table(self::TABLE)->where('id', $link->id)->update([
            'status' => 'redeemed',
            'redeemed_at' => self::date($redeemedAt) ?? Carbon::today()->toDateString(),
            'updated_at' => Carbon::now(),
        ]);

        $lead = $link->lead_id ? Lead::find($link->lead_id) : null;

        if ($lead) {
            if ($seats !== null) {
                self::saveSeatsBought($lead, $seats);
            }

            self::moveTo($lead, 'subscribed', true);
        }

        return null;
    }

    /**
     * Put a link given by mistake back to unused. Only links given to a lead in the CRM:
     * a link shared elsewhere (the Skimify coin rewards, say) is out of our hands.
     */
    public static function release(object $link): ?string
    {
        if ($link->status !== 'shared' || ! $link->lead_id) {
            return 'Only a shared link given to a lead can be released.';
        }

        DB::table(self::TABLE)->where('id', $link->id)->update([
            'status' => 'unused',
            'shared_at' => null,
            'lead_id' => null,
            'updated_at' => Carbon::now(),
        ]);

        return null;
    }

    /**
     * Move a lead to a stage of its own pipeline, forward only unless $evenBackwards, the
     * way the lead board does: saving only the stage. (LeadRepository::update() with no
     * attribute list would also save every attribute and drop the lead's Collateral.)
     */
    public static function moveTo(Lead $lead, string $code, bool $evenBackwards = false): void
    {
        $targetId = PipelineResolver::stageId((int) $lead->lead_pipeline_id, $code);

        if (! $targetId || (int) $lead->lead_pipeline_stage_id === $targetId) {
            return;
        }

        if (! $evenBackwards) {
            $current = DB::table('lead_pipeline_stages')->where('id', $lead->lead_pipeline_stage_id)->value('sort_order');
            $target = DB::table('lead_pipeline_stages')->where('id', $targetId)->value('sort_order');

            if ($current !== null && (int) $current >= (int) $target) {
                return;
            }
        }

        Event::dispatch('lead.update.before', $lead->id);

        $lead = app(LeadRepository::class)->update([
            'entity_type' => 'leads',
            'lead_pipeline_stage_id' => $targetId,
        ], $lead->id, ['lead_pipeline_stage_id']);

        Event::dispatch('lead.update.after', $lead);
    }

    /** A date as Y-m-d, or null when it isn't one. */
    public static function date(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $date = Carbon::parse(trim($value));
        } catch (Throwable) {
            return null;
        }

        return $date->year >= 2020 && $date->year <= 2100 ? $date->toDateString() : null;
    }

    /** CSV cell text that a spreadsheet won't run as a formula. */
    public static function csvCell(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    /** One import row as table fields, with the status it implies. */
    private static function incoming(array $link, ?string $batch): array
    {
        $sharedWith = self::text($link['shared_with'] ?? null);
        $customer = self::text($link['customer'] ?? null);
        $sharedAt = self::date($link['shared_at'] ?? null);
        $redeemedAt = self::date($link['redeemed_at'] ?? null);

        $status = 'unused';

        if ($sharedWith !== null || $sharedAt !== null || $customer !== null) {
            $status = 'shared';
        }

        if ($redeemedAt !== null || ($link['redeemed'] ?? false) === true) {
            $status = 'redeemed';
        }

        return [
            'batch' => self::text($batch, 64),
            'status' => $status,
            'shared_at' => $sharedAt,
            'shared_with' => $sharedWith,
            'redeemed_at' => $redeemedAt,
            'customer_name' => $customer,
        ];
    }

    /** What an import may change on an existing link: a later status, and empty fields. */
    private static function forwardChanges(object $row, array $fields): array
    {
        $rank = array_flip(self::STATUSES);
        $changes = [];

        if (($rank[$fields['status']] ?? 0) > ($rank[$row->status] ?? 0)) {
            $changes['status'] = $fields['status'];
        }

        foreach (['batch', 'shared_at', 'shared_with', 'redeemed_at', 'customer_name'] as $field) {
            if (($row->{$field} === null || $row->{$field} === '') && $fields[$field] !== null) {
                $changes[$field] = $fields[$field];
            }
        }

        return $changes;
    }

    /** Trimmed one-line text of at most $max characters, or null when empty. */
    private static function text(mixed $value, int $max = 191): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private static function saveSeatsBought(Lead $lead, int $seats): void
    {
        $attributes = app(AttributeRepository::class)->findWhere([
            'entity_type' => 'leads',
            'code' => 'seats_bought',
        ]);

        app(AttributeValueRepository::class)->save([
            'entity_type' => 'leads',
            'entity_id' => $lead->id,
            'seats_bought' => (string) max(0, $seats),
        ], $attributes);
    }
}
