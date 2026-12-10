<?php

declare(strict_types=1);

namespace TodayTixCalendar\Providers\TodayTixCalendar;

use DateTimeImmutable;
use DateTimeZone;
use TodayTixCalendar\Engine\Availability;
use TodayTixCalendar\Engine\BuyLinkBuilder;
use TodayTixCalendar\Engine\CalendarModel;
use TodayTixCalendar\Engine\CalendarMonth;
use TodayTixCalendar\Engine\Http\TransportException;
use TodayTixCalendar\Engine\OverrideResolver;
use TodayTixCalendar\Engine\PerformanceRef;
use TodayTixCalendar\Engine\Showtime;
use TodayTixCalendar\Engine\SoldOutResolver;
use TodayTixCalendar\Engine\TodayTixClient;
use TodayTixCalendar\Providers\TodayTixCalendar\Http\WpHttpTransport;

/**
 * The WordPress glue around the engine: config, caching, cron, canonical store,
 * overrides. This is the boundary that keeps the engine pure.
 *
 * Two responsibilities, deliberately separated:
 *   - {@see refresh()}  — WRITES the cache. Talks to TodayTix, grows the canonical
 *                          schedule, resolves sold-out, stores the run. Called by
 *                          WP-Cron (~10 min), never at request time.
 *   - {@see getCalendar()} — READS the cache and assembles the month grids. Never
 *                          blocks on the API; on a cold cache it serves last-known-
 *                          good and lets cron warm things. This is what render.php
 *                          calls.
 *
 * Site config (show id, white-label base URL, timezone, run window) comes through
 * the `todaytix_calendar/config` filter so the package carries no per-show data —
 * the consuming theme supplies it. With no show id configured, everything no-ops.
 */
final class TodayTixCalendarService
{
    /** Rendered-run cache (transient; Redis-backed on prod). */
    private const CACHE_KEY = 'todaytix_calendar_run';

    /** Resilience copy served when the transient is cold or the API is down. */
    private const LAST_GOOD = 'todaytix_calendar_last_good';

    /** Ever-growing schedule of every performance seen — the sold-out baseline. */
    private const CANONICAL = 'todaytix_canonical_schedule';

    /** Manual state overrides {performanceId: stateSlug}, applied last. */
    private const OVERRIDES = 'todaytix_status_overrides';

    public const CRON_HOOK       = 'todaytix_calendar_refresh';
    public const CRON_SCHEDULE   = 'todaytix_calendar_ten_minutes';
    private const CACHE_TTL      = 600; // 10 minutes, Marc-approved.

    public function __construct(
        private readonly WpHttpTransport $transport,
    ) {}

    /* ---------------------------------------------------------------------------
     * Read path — cheap, pure, never hits the network. Called by render.php.
     * ------------------------------------------------------------------------ */

    /**
     * The full set of month grids for the run, ready to render.
     *
     * @return CalendarMonth[] Empty if unconfigured or if there is no data at all.
     */
    public function getCalendar(): array
    {
        $config = $this->config();
        if ($config['show_id'] <= 0) {
            return [];
        }

        $timezone = $this->timezone($config);
        $run      = $this->resolvedRun();

        // Author-controlled status visibility: drop performances whose state is
        // toggled off. Empty-then-trimmed days/months fall out naturally downstream.
        $visible = is_array($config['visible_states']) ? $config['visible_states'] : ['available', 'limited', 'sold_out'];
        $run = array_values(array_filter($run, static fn (Showtime $s): bool => in_array($s->availability->value, $visible, true)));

        $model = new CalendarModel(
            $timezone,
            new DateTimeImmutable('now', $timezone),
            new BuyLinkBuilder((string) $config['base_url'], (int) $config['show_id'], (string) $config['buy_path_template']),
            (int) $config['week_starts_on'],
            is_array($config['state_labels']) ? $config['state_labels'] : [],
            is_array($config['buyable_states']) ? $config['buyable_states'] : ['available', 'limited'],
            (bool) ($config['show_price'] ?? false),
            (string) ($config['time_format'] ?? ''),
            (bool) ($config['trim_leading_weeks'] ?? false),
            (bool) ($config['hide_past_performances'] ?? false),
        );

        [$start, $end] = $this->renderRange($config, $run, $timezone);

        return $model->build($run, $start, $end);
    }

    /**
     * The resolved run (cache-backed, overrides applied), sorted chronologically.
     * The building block behind both {@see getCalendar()} and the REST endpoint.
     * Never blocks on the API; warms a cold cache synchronously the first time.
     *
     * @return Showtime[]
     */
    public function resolvedRun(): array
    {
        return $this->applyOverrides($this->baseRun());
    }

    /**
     * The run as TodayTix reports it — cache-backed, sold-out resolved, but with **no
     * manual overrides applied**. This is what the admin screen lists, so an editor
     * always sees the feed's own opinion next to whatever they've overridden it with.
     *
     * @return Showtime[]
     */
    public function baseRun(): array
    {
        $config = $this->config();
        if ($config['show_id'] <= 0) {
            return [];
        }

        $timezone = $this->timezone($config);
        $run      = $this->cachedRun($timezone);

        if ($run === null) {
            // Truly cold (no transient, no last-good): warm it once, synchronously.
            $run = $this->refresh() ?? [];
        }

        return $run;
    }

    /**
     * The stored manual overrides, pruned to the current run so orphans (e.g. a seeded
     * slot that later self-healed into the feed under a real id) never surface.
     *
     * @return array<int, string> Sparse {performanceId: stateSlug}.
     */
    public function overrides(): array
    {
        $stored = get_option(self::OVERRIDES, []);

        return OverrideResolver::prune(is_array($stored) ? $stored : [], $this->baseRun());
    }

    /**
     * Persist editor-submitted overrides. Everything the engine rejects — unknown
     * performances, bad slugs, "use TodayTix", and promoting a seeded performance to a
     * buyable state — is dropped here rather than stored.
     *
     * @param array<array-key, mixed> $raw Submitted {performanceId: stateSlug}.
     *
     * @return array<int, string> What was actually stored.
     */
    public function saveOverrides(array $raw): array
    {
        $clean = OverrideResolver::normalize($raw, $this->baseRun());

        if ($clean === []) {
            delete_option(self::OVERRIDES);
        } else {
            update_option(self::OVERRIDES, $clean, false);
        }

        return $clean;
    }

    /**
     * The lowest price across still-buyable performances, formatted for display
     * (e.g. "$89"), for a run-level "Tickets from …" line. Null if nothing is on
     * sale or the feed carried no prices.
     */
    public function getPriceFrom(): ?string
    {
        if (!($this->config()['show_price'] ?? false)) {
            return null; // price display is off (Marc's call for View — reversible via config)
        }

        $lowest = null;
        foreach ($this->resolvedRun() as $showtime) {
            if (!$showtime->availability->isBuyable() || $showtime->priceValue === null) {
                continue;
            }
            if ($lowest === null || $showtime->priceValue < $lowest->priceValue) {
                $lowest = $showtime;
            }
        }

        if ($lowest === null) {
            return null;
        }

        return $lowest->priceDisplay ?? ('$' . $lowest->priceValue);
    }

    /* ---------------------------------------------------------------------------
     * Write path — the only place that talks to TodayTix. Called by WP-Cron.
     * ------------------------------------------------------------------------ */

    /**
     * Fetch the live feed, grow the canonical schedule, resolve sold-out, and cache
     * the resulting run. On any API failure the caches are left untouched so the last
     * good data keeps serving.
     *
     * @return Showtime[]|null The resolved run, or null if the refresh failed.
     */
    public function refresh(): ?array
    {
        $config = $this->config();
        if ($config['show_id'] <= 0) {
            return null;
        }

        $timezone = $this->timezone($config);
        $client   = new TodayTixClient($this->transport, $timezone);

        try {
            $feed = $client->fetchShowtimes((int) $config['show_id']);
        } catch (TransportException $e) {
            return null; // Keep last-known-good; never blank the calendar on an outage.
        }

        $canonical = SoldOutResolver::mergeCanonical($this->canonical($timezone), $feed);
        $canonical = $this->applySoldOutSeed($canonical, $feed, $timezone, $config);
        $this->storeCanonical($canonical);

        $run        = (new SoldOutResolver())->resolve($canonical, $feed);
        $serialized = array_map(static fn (Showtime $s): array => $s->toArray(), $run);

        set_transient(self::CACHE_KEY, $serialized, self::CACHE_TTL);
        update_option(self::LAST_GOOD, $serialized, false);

        return $run;
    }

    /* ---------------------------------------------------------------------------
     * Cron wiring — the provider calls these on activation / hook fire.
     * ------------------------------------------------------------------------ */

    /** Ensure the recurring refresh event exists. Idempotent. */
    public function scheduleCron(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK);
        }
    }

    /** Tear down the recurring event (theme switch / deactivate). */
    public function unscheduleCron(): void
    {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp !== false) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
        }
    }

    /**
     * Register a 10-minute cron interval. Hooked on `cron_schedules`.
     *
     * @param array<string,array{interval:int,display:string}> $schedules
     *
     * @return array<string,array{interval:int,display:string}>
     */
    public function registerCronInterval(array $schedules): array
    {
        $schedules[self::CRON_SCHEDULE] = [
            'interval' => self::CACHE_TTL,
            'display'  => __('Every 10 minutes (TodayTix calendar)', 'todaytix-calendar'),
        ];

        return $schedules;
    }

    /* ---------------------------------------------------------------------------
     * Internals.
     * ------------------------------------------------------------------------ */

    /**
     * Resolved run from the transient, falling back to the persistent last-good copy.
     * Returns null only when neither exists (a genuinely cold cache).
     *
     * @return Showtime[]|null
     */
    private function cachedRun(DateTimeZone $timezone): ?array
    {
        $data = get_transient(self::CACHE_KEY);

        if ($data === false) {
            $data = get_option(self::LAST_GOOD, null);
            $this->ensureRefreshScheduled(); // warm the transient out-of-band
        }

        if (!is_array($data)) {
            return null;
        }

        return array_map(static fn (array $row): Showtime => Showtime::fromArray($row, $timezone), $data);
    }

    /** Apply manual overrides last, so a human can force a state the feed disagrees with. */
    private function applyOverrides(array $run): array
    {
        $overrides = get_option(self::OVERRIDES, []);
        if (!is_array($overrides) || $overrides === []) {
            return $run;
        }

        return array_map(static function (Showtime $showtime) use ($overrides): Showtime {
            $slug  = $overrides[$showtime->id] ?? null;
            $state = is_string($slug) ? Availability::tryFrom($slug) : null;

            return $state === null
                ? $showtime
                : new Showtime($showtime->id, $showtime->datetime, $state, $showtime->seatsAvailable, $showtime->priceDisplay);
        }, $run);
    }

    /**
     * The persisted canonical schedule as engine refs.
     *
     * @return PerformanceRef[]
     */
    private function canonical(DateTimeZone $timezone): array
    {
        $stored = get_option(self::CANONICAL, []);
        if (!is_array($stored)) {
            return [];
        }

        $refs = [];
        foreach ($stored as $row) {
            if (is_array($row) && isset($row['id'], $row['datetime'])) {
                $refs[] = PerformanceRef::fromArray($row, $timezone);
            }
        }

        return $refs;
    }

    /**
     * Parse the configured `sold_out_seed` local datetime strings into the show
     * timezone and merge them into the canonical schedule via {@see
     * SoldOutResolver::seedSoldOut()} (where the real, testable logic lives). Thin
     * WP-glue: config parsing here, set reconciliation in the engine.
     *
     * @param PerformanceRef[]     $canonical
     * @param Showtime[]           $feed
     * @param array<string, mixed> $config
     *
     * @return PerformanceRef[]
     */
    private function applySoldOutSeed(array $canonical, array $feed, DateTimeZone $tz, array $config): array
    {
        $raw = is_array($config['sold_out_seed'] ?? null) ? $config['sold_out_seed'] : [];
        if ($raw === []) {
            return $canonical;
        }

        $seed = [];
        foreach ($raw as $value) {
            try {
                $seed[] = new DateTimeImmutable((string) $value, $tz);
            } catch (\Exception $e) {
                // Skip an unparseable seed entry rather than fatal on a config typo.
            }
        }

        return SoldOutResolver::seedSoldOut($canonical, $feed, $seed);
    }

    /** @param PerformanceRef[] $canonical */
    private function storeCanonical(array $canonical): void
    {
        update_option(
            self::CANONICAL,
            array_map(static fn (PerformanceRef $ref): array => $ref->toArray(), $canonical),
            false,
        );
    }

    private function ensureRefreshScheduled(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time(), self::CRON_HOOK);
        }
    }

    /**
     * The month window to render. Prefers explicit run_start/run_end from config
     * (authoritative, so empty early months still render); otherwise derives the span
     * from the data; otherwise falls back to the current month.
     *
     * @return array{0:DateTimeImmutable,1:DateTimeImmutable}
     */
    private function renderRange(array $config, array $run, DateTimeZone $timezone): array
    {
        $start = $this->parseDate((string) $config['run_start'], $timezone);
        $end   = $this->parseDate((string) $config['run_end'], $timezone);

        if ($start === null || $end === null) {
            $dates = array_map(static fn (Showtime $s): DateTimeImmutable => $s->datetime, $run);
            if ($dates !== []) {
                $start ??= min($dates);
                $end   ??= max($dates);
            }
        }

        $now = new DateTimeImmutable('now', $timezone);

        return [$start ?? $now, $end ?? $now];
    }

    private function parseDate(string $value, DateTimeZone $timezone): ?DateTimeImmutable
    {
        if (trim($value) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value, $timezone);
        } catch (\Exception $e) {
            return null;
        }
    }

    private function timezone(array $config): DateTimeZone
    {
        try {
            return new DateTimeZone((string) $config['timezone']);
        } catch (\Exception $e) {
            return new DateTimeZone('America/New_York');
        }
    }

    /**
     * Site configuration. The package ships inert defaults; the consuming theme
     * supplies real values via the filter (see the AVFTB Theme bootstrap).
     *
     * @return array{show_id:int,base_url:string,timezone:string,run_start:string,run_end:string,week_starts_on:int,buy_path_template:string}
     */
    public function config(): array
    {
        $defaults = [
            'show_id'           => 0,
            'base_url'          => '',
            'timezone'          => 'America/New_York',
            'run_start'         => '',
            'run_end'           => '',
            'week_starts_on'    => 0,
            // Per-performance deep link lands here later (see BuyLinkBuilder); the
            // month route is the safe placeholder until the exact route is confirmed.
            'buy_path_template' => BuyLinkBuilder::MONTH_TEMPLATE,
            // Which availability states the calendar renders (author-toggleable).
            'visible_states'    => ['available', 'limited', 'sold_out'],
            // Per-state display label ('' = no marker/highlight) and which states are
            // clickable. Generic defaults; a site (e.g. AVFTB) overrides to rename
            // Available→"Best Availability" and keep sold-out clickable.
            'state_labels'      => [],
            'buyable_states'    => ['available', 'limited'],
            // Whether to show prices ("Tickets from $X" + per-performance). Off by
            // default — View doesn't surface price on desktop; flip on per show.
            'show_price'        => false,
            // Per-performance time format (PHP date()). Empty = the built-in short
            // label ("2 PM" / "7:30 PM"); set e.g. 'g:i' for "2:00" / "7:30".
            'time_format'       => '',
            // Drop the opening month's leading weeks that end before the first
            // performance (a run opening on the 27th shows its last two rows, not
            // three empty ones above them). Off by default; later months are untouched.
            'trim_leading_weeks' => false,
            // Remove each performance from the calendar once its start time passes,
            // rather than graying out the whole day at midnight. Off by default.
            'hide_past_performances' => false,
            // Performances known to exist but that will never appear in the live
            // feed — typically an early run that sold out before we started polling,
            // so no TodayTix id was ever captured for them. Each entry is a local
            // datetime string ('Y-m-d H:i', show timezone). They're seeded into the
            // canonical schedule with synthetic ids and always resolve SOLD_OUT (a
            // seed slot the feed later carries is dropped, so the live entry wins).
            'sold_out_seed'     => [],
            // ACF hub group to attach the "Ticket Calendar" tab to. Empty = no tab,
            // so the package stays config-filter-only + portable; a consuming site
            // supplies its Settings-Hub group key here to get the CMS surface.
            'settings_group'    => '',
            'settings_order'    => 60,
        ];

        $filtered = apply_filters('todaytix_calendar/config', $defaults);
        $config   = array_merge($defaults, is_array($filtered) ? $filtered : []);

        // When a hub is wired, CMS field values take precedence (once entered).
        if ($config['settings_group'] !== '' && function_exists('get_field')) {
            $config = array_merge($config, $this->cmsConfig());
        }

        return $config;
    }

    /**
     * Read the "Ticket Calendar" hub-tab values (ACF options), returning only the
     * keys that are actually set — so they overlay, not clobber, the config defaults.
     *
     * @return array<string,mixed>
     */
    private function cmsConfig(): array
    {
        $out = [];

        // Status toggles → visible_states. Unset (never saved) counts as ON.
        $states = [];
        foreach (['available' => 'todaytix_show_available', 'limited' => 'todaytix_show_limited', 'sold_out' => 'todaytix_show_sold_out'] as $state => $field) {
            $v = get_field($field, 'option');
            if ($v === null || $v) {
                $states[] = $state;
            }
        }
        $out['visible_states'] = $states;

        return $out;
    }
}
