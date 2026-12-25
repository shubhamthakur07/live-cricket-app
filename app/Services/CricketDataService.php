<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

class CricketDataService
{
    protected string $provider;
    protected string $localUrl;
    protected string $baseUrl = 'https://api.cricapi.com/v1';
    protected string $apiKey;

    protected int $currentMatchesTtl;
    protected int $matchDetailTtl;
    protected int $scorecardTtl;

    public function __construct()
    {
        $this->provider = (string) config('services.cricket.provider', 'local');
        $this->localUrl = rtrim((string) config('services.cricket.local_url', 'http://127.0.0.1:6020'), '/');
        $this->apiKey = (string) config('services.cricket.api_key');

        // If local provider: short TTL (5-10s) because there is no API limit!
        // If CricAPI provider: long TTL to preserve 100 hits/day limit.
        $isLocal = ($this->provider === 'local');
        $this->currentMatchesTtl = (int) config('services.cricket.ttl.current_matches', $isLocal ? 10 : 900);
        $this->matchDetailTtl = (int) config('services.cricket.ttl.match_detail', $isLocal ? 10 : 1800);
        $this->scorecardTtl = (int) config('services.cricket.ttl.scorecard', $isLocal ? 10 : 1800);
    }

    protected function cacheKey(string $key): string
    {
        return 'cricket_' . $key;
    }

    protected function get(string $endpoint, array $params = [], int $ttl = 0, string $cacheKey = ''): mixed
    {
        $cKey = $cacheKey ?: $this->cacheKey(md5($endpoint . serialize($params)));
        $backupKey = "{$cKey}_backup";

        if ($ttl > 0) {
            $cached = Cache::get($cKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        $result = $this->doRequest($endpoint, $params);
        $isError = !is_array($result) || isset($result['error']) || (($result['status'] ?? '') === 'failure');

        if (!$isError) {
            if ($ttl > 0) {
                Cache::put($cKey, $result, $ttl);
                Cache::put($backupKey, $result, now()->addHours(24));
            }
            return $result;
        }

        // Fallback to last known good data when daily quota/rate-limit is hit
        if ($ttl > 0) {
            $backup = Cache::get($backupKey);
            if (is_array($backup) && !empty($backup['data'])) {
                Cache::put($cKey, $backup, 120);
                return $backup;
            }
        }

        return $result;
    }

    protected function recordApiHit(string $provider, string $endpoint): void
    {
        $date = now()->utc()->toDateString();
        $ttl = now()->addDays(14);
        $base = $this->cacheKey("api_hits_{$date}");
        $cleanEndpoint = trim(strtok($endpoint, '?') ?: $endpoint, '/');

        foreach ([
            "{$base}_total",
            "{$base}_{$provider}",
            "{$base}_ep_{$provider}_" . md5($cleanEndpoint),
        ] as $key) {
            if (!Cache::has($key)) {
                Cache::add($key, 0, $ttl);
            }
            Cache::increment($key);
        }

        $endpointsKey = "{$base}_endpoints";
        $endpoints = Cache::get($endpointsKey, []);
        $epTag = "{$provider}:/{$cleanEndpoint}";
        if (!in_array($epTag, $endpoints, true)) {
            $endpoints[] = $epTag;
            Cache::put($endpointsKey, $endpoints, $ttl);
        }

        Cache::put("{$base}_meta", [
            'last_hit_at' => now()->utc()->toIso8601String(),
            'last_provider' => $provider,
            'last_endpoint' => "/{$cleanEndpoint}",
        ], $ttl);
    }

    public function getApiStats(?string $date = null): array
    {
        $targetDate = ($date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date))
            ? $date
            : now()->utc()->toDateString();

        $readDay = function (string $day): array {
            $base = $this->cacheKey("api_hits_{$day}");
            $endpoints = [];
            foreach (Cache::get("{$base}_endpoints", []) as $epTag) {
                [$prov, $path] = array_pad(explode(':', $epTag, 2), 2, '');
                $clean = ltrim($path, '/');
                $endpoints[$epTag] = (int) Cache::get("{$base}_ep_{$prov}_" . md5($clean), 0);
            }
            arsort($endpoints);

            return [
                'date' => $day,
                'total' => (int) Cache::get("{$base}_total", 0),
                'local' => (int) Cache::get("{$base}_local", 0),
                'cricapi' => (int) Cache::get("{$base}_cricapi", 0),
                'endpoints' => $endpoints,
                'meta' => Cache::get("{$base}_meta"),
            ];
        };

        $recent = [];
        for ($i = 0; $i < 7; $i++) {
            $d = now()->utc()->subDays($i)->toDateString();
            $dayBase = $this->cacheKey("api_hits_{$d}");
            $recent[] = [
                'date' => $d,
                'total' => (int) Cache::get("{$dayBase}_total", 0),
                'local' => (int) Cache::get("{$dayBase}_local", 0),
                'cricapi' => (int) Cache::get("{$dayBase}_cricapi", 0),
            ];
        }

        return [
            'provider' => $this->provider,
            'cricapi_configured' => !empty($this->apiKey),
            'timezone' => 'UTC',
            'stats' => $readDay($targetDate),
            'last_7_days' => $recent,
        ];
    }

    protected function doRequest(string $endpoint, array $params = []): mixed
    {
        // 1. Try local service first if provider is local
        if ($this->provider === 'local') {
            try {
                $url = "{$this->localUrl}/" . ltrim($endpoint, '/');
                $this->recordApiHit('local', $endpoint);
                $response = Http::timeout(5)
                    ->withHeaders(['Accept' => 'application/json'])
                    ->get($url, $params);

                if ($response->successful()) {
                    $json = $response->json();
                    if (is_array($json) && (($json['status'] ?? '') === 'failure')) {
                        return ['error' => (string) ($json['reason'] ?? 'CricAPI request failed')];
                    }
                    return $json;
                }
            } catch (\Throwable $e) {
                // Local request failed, fall through to fallback or return error
            }
        }

        // 2. CricAPI fallback if API key is set
        if (!empty($this->apiKey)) {
            try {
                $this->recordApiHit('cricapi', $endpoint);
                $response = Http::timeout(10)
                    ->withHeaders(['Accept' => 'application/json'])
                    ->get("{$this->baseUrl}/{$endpoint}", array_merge($params, ['apikey' => $this->apiKey]));

                if ($response->successful()) {
                    $json = $response->json();
                    if (is_array($json) && (($json['status'] ?? '') === 'failure')) {
                        return ['error' => (string) ($json['reason'] ?? 'CricAPI request failed')];
                    }
                    return $json;
                }

                if ($response->status() === 429) {
                    return ['error' => 'API rate limit exceeded. Please try again later.'];
                }

                return ['error' => "API error: {$response->status()} {$response->body()}"];
            } catch (\Throwable $e) {
                return ['error' => 'Failed to fetch data: ' . $e->getMessage()];
            }
        }

        return ['error' => 'Live Cricket Service unavailable'];
    }

    public function getCurrentMatches(): array
    {
        if ($this->provider === 'local') {
            $raw = Cache::remember($this->cacheKey('current_matches'), $this->currentMatchesTtl, function () {
                try {
                    $this->recordApiHit('local', 'matches');
                    $response = Http::timeout(5)->get("{$this->localUrl}/matches");
                    if ($response->successful()) {
                        return $response->json();
                    }
                } catch (\Throwable $e) {
                    // ignore and try fallback
                }
                return null;
            });

            if ($raw && isset($raw['data']) && is_array($raw['data'])) {
                return $this->normalizeMatches($raw);
            }
        }

        // CricAPI fallback
        $raw = $this->get('currentMatches', ['offset' => 0], $this->currentMatchesTtl, $this->cacheKey('current_matches'));
        return $this->normalizeMatches($raw);
    }

    public function getUpcomingMatches(): array
    {
        if ($this->provider === 'local') {
            $all = $this->getCurrentMatches();
            return collect($all)->where('status', 'scheduled')->values()->toArray();
        }

        $raw = $this->get('matches', ['offset' => 0], $this->currentMatchesTtl, $this->cacheKey('all_matches'));
        if (empty($raw) || isset($raw['error'])) {
            return [];
        }
        $matches = $this->normalizeMatches($raw);
        return collect($matches)->where('status', 'scheduled')->values()->toArray();
    }

    public function getCricketNews(): array
    {
        if ($this->provider === 'local') {
            $raw = Cache::remember($this->cacheKey('cricket_news'), 60, function () {
                try {
                    $this->recordApiHit('local', 'news');
                    $response = Http::timeout(5)->get("{$this->localUrl}/news");
                    if ($response->successful()) {
                        return $response->json();
                    }
                } catch (\Throwable $e) {
                    // ignore
                }
                return null;
            });

            if ($raw && isset($raw['data']) && is_array($raw['data'])) {
                return $raw['data'];
            }
        }
        return [];
    }

    public function getMatchDetails(string $matchId): array
    {
        if ($this->provider === 'local') {
            $raw = Cache::remember($this->cacheKey("match_{$matchId}"), $this->matchDetailTtl, function () use ($matchId) {
                try {
                    $this->recordApiHit('local', "match/{$matchId}");
                    $response = Http::timeout(5)->get("{$this->localUrl}/match/{$matchId}");
                    if ($response->successful()) {
                        return $response->json();
                    }
                } catch (\Throwable $e) {
                    // ignore
                }
                return null;
            });

            if ($raw && isset($raw['data'])) {
                return $this->normalizeMatchDetail($raw);
            }
        }

        $raw = $this->get('match_info', ['id' => $matchId], $this->matchDetailTtl, $this->cacheKey("match_{$matchId}"));
        return $this->normalizeMatchDetail($raw);
    }

    public function getMatchScorecard(string $matchId): array
    {
        if ($this->provider === 'local') {
            return Cache::remember($this->cacheKey("scorecard_{$matchId}"), $this->scorecardTtl, function () use ($matchId) {
                try {
                    $this->recordApiHit('local', "scorecard/{$matchId}");
                    $response = Http::timeout(5)->get("{$this->localUrl}/scorecard/{$matchId}");
                    if ($response->successful()) {
                        return $response->json();
                    }
                } catch (\Throwable $e) {
                    // ignore
                }
                return ['status' => 'error', 'data' => ['batting' => [], 'bowling' => []]];
            });
        }

        $raw = $this->get('match_scorecard', ['id' => $matchId], $this->scorecardTtl, $this->cacheKey("scorecard_{$matchId}"));

        if (!is_array($raw) || isset($raw['error']) || !isset($raw['data']) || !is_array($raw['data'])) {
            return ['status' => 'error', 'data' => ['batting' => [], 'bowling' => [], 'innings' => []]];
        }

        return $this->normalizeCricApiScorecard($raw['data']);
    }

    protected function normalizeCricApiScorecard(array $data): array
    {
        $rawInnings = $data['scorecard'] ?? [];
        if (!is_array($rawInnings)) {
            $rawInnings = [];
        }

        $innings = [];
        foreach ($rawInnings as $inn) {
            if (!is_array($inn)) {
                continue;
            }

            $batting = [];
            foreach (($inn['batting'] ?? []) as $b) {
                if (!is_array($b)) {
                    continue;
                }
                $batsman = $b['batsman'] ?? [];
                $batting[] = [
                    'id' => (string) ($batsman['id'] ?? ''),
                    'name' => (string) ($batsman['name'] ?? ($b['name'] ?? 'Batter')),
                    'out' => (string) ($b['dismissal-text'] ?? ''),
                    'runs' => (int) ($b['r'] ?? 0),
                    'balls' => (int) ($b['b'] ?? 0),
                    'fours' => (int) ($b['4s'] ?? 0),
                    'sixes' => (int) ($b['6s'] ?? 0),
                    'strikeRate' => (string) ($b['sr'] ?? 0),
                ];
            }

            $bowling = [];
            foreach (($inn['bowling'] ?? []) as $bw) {
                if (!is_array($bw)) {
                    continue;
                }
                $bowler = $bw['bowler'] ?? [];
                $bowling[] = [
                    'id' => (string) ($bowler['id'] ?? ''),
                    'name' => (string) ($bowler['name'] ?? ($bw['name'] ?? 'Bowler')),
                    'overs' => (string) ($bw['o'] ?? 0),
                    'maidens' => (int) ($bw['m'] ?? 0),
                    'runs' => (int) ($bw['r'] ?? 0),
                    'wickets' => (int) ($bw['w'] ?? 0),
                    'economy' => (string) ($bw['eco'] ?? 0),
                ];
            }

            $innings[] = [
                'inning' => (string) ($inn['inning'] ?? 'Innings'),
                'batting' => $batting,
                'bowling' => $bowling,
            ];
        }

        $firstInning = $innings[0] ?? ['batting' => [], 'bowling' => []];

        return [
            'status' => 'success',
            'data' => [
                'innings' => $innings,
                'batting' => $firstInning['batting'],
                'bowling' => $firstInning['bowling'],
            ],
        ];
    }

    public function getPlayerProfile(string $playerId, string $name = ''): array
    {
        if ($this->provider !== 'local') {
            return ['status' => 'error', 'message' => 'Player profile is not available in CricAPI mode'];
        }

        $cacheKey = $this->cacheKey("player_{$playerId}");
        return Cache::remember($cacheKey, 3600, function () use ($playerId, $name) {
            try {
                $this->recordApiHit('local', "player/{$playerId}");
                $response = Http::timeout(6)->get("{$this->localUrl}/player/{$playerId}", [
                    'name' => $name,
                ]);
                if ($response->successful()) {
                    $json = $response->json();
                    if (is_array($json) && (($json['status'] ?? '') === 'failure')) {
                        return ['error' => (string) ($json['reason'] ?? 'CricAPI request failed')];
                    }
                    return $json;
                }
            } catch (\Throwable $e) {
                // ignore
            }
            return ['status' => 'error', 'message' => 'Player profile not found'];
        });
    }

    public function normalizeScore(?array $rawScores): ?array
    {
        if (empty($rawScores) || !is_array($rawScores)) {
            return null;
        }

        $scores = [];
        foreach ($rawScores as $s) {
            if (!is_array($s)) {
                continue;
            }

            $inningName = (string) ($s['inning'] ?? $s['batting_team'] ?? $s['team'] ?? '');
            $runs = isset($s['r']) ? (int) $s['r'] : (isset($s['runs']) ? (int) $s['runs'] : 0);
            $wickets = isset($s['w']) ? (int) $s['w'] : (isset($s['wickets']) ? (int) $s['wickets'] : 0);
            $rawOvers = $s['o'] ?? $s['overs'] ?? null;
            $overs = ($rawOvers !== null && $rawOvers !== '' && $rawOvers !== '0' && $rawOvers !== 0 && $rawOvers !== '0.0') ? (string) $rawOvers : null;
            $displayScore = (string) ($s['display_score'] ?? "{$runs}/{$wickets}");

            $scores[] = [
                'inning' => $inningName,
                'batting_team' => $inningName,
                'runs' => $runs,
                'r' => $runs,
                'wickets' => $wickets,
                'w' => $wickets,
                'overs' => $overs,
                'o' => $overs,
                'display_score' => $displayScore,
            ];
        }

        return !empty($scores) ? $scores : null;
    }

    protected function normalizeMatches(array|false|null $raw): array
    {
        if (!$raw || !isset($raw['data']) || !is_array($raw['data'])) {
            return [];
        }

        $matches = [];

        foreach ($raw['data'] as $match) {
            $statusText = (string) ($match['status_text'] ?? $match['status'] ?? '');
            $matchStarted = (bool) ($match['matchStarted'] ?? false);
            $matchEnded = (bool) ($match['matchEnded'] ?? false);

            $mappedStatus = $this->mapStatus($statusText, $matchStarted, $matchEnded);

            $matches[] = [
                'id' => (string) ($match['id'] ?? ''),
                'name' => (string) ($match['name'] ?? ''),
                'status' => $mappedStatus,
                'status_text' => $statusText,
                'series' => (string) ($match['series'] ?? $match['series_name'] ?? 'Other Matches'),
                'series_name' => (string) ($match['series_name'] ?? $match['series'] ?? 'Other Matches'),
                'venue' => (string) ($match['venue'] ?? ''),
                'matchType' => (string) ($match['matchType'] ?? ''),
                'teams' => $match['teams'] ?? [],
                'score' => $this->normalizeScore($match['score'] ?? null),
                'dateTimeGMT' => (string) ($match['dateTimeGMT'] ?? ''),
                'hasJadouT20League' => (int) ($match['hasJadouT20League'] ?? 0),
                'matchStarted' => $matchStarted || ($mappedStatus === 'live' || $mappedStatus === 'completed'),
                'matchEnded' => $matchEnded || ($mappedStatus === 'completed'),
            ];
        }

        return $matches;
    }

    protected function normalizeMatchDetail(array $raw): array
    {
        
        if (!$raw || isset($raw['error']) || !isset($raw['data'])) {
            return [];
        }

        $data = $raw['data'] ?? [];
        $statusText = (string) ($data['status_text'] ?? $data['status'] ?? '');
        $matchStarted = (bool) ($data['matchStarted'] ?? false);
        $matchEnded = (bool) ($data['matchEnded'] ?? false);
        $mappedStatus = $this->mapStatus($statusText, $matchStarted, $matchEnded);

        return [
            'id' => (string) ($data['id'] ?? ''),
            'name' => (string) ($data['name'] ?? $data['title'] ?? ''),
            'status' => $mappedStatus,
            'status_text' => $statusText,
            'venue' => (string) ($data['venue'] ?? ''),
            'matchType' => (string) ($data['matchType'] ?? ''),
            'teams' => $data['teams'] ?? [],
            'score' => $this->normalizeScore($data['score'] ?? null),
            'dateTimeGMT' => (string) ($data['dateTimeGMT'] ?? ''),
            'matchStarted' => $matchStarted || ($mappedStatus === 'live' || $mappedStatus === 'completed'),
            'matchEnded' => $matchEnded || ($mappedStatus === 'completed'),
            'tossWinner' => (string) ($data['tossWinner'] ?? ''),
            'tossChoice' => (string) ($data['tossChoice'] ?? ''),
            'winnerTeam' => (string) ($data['winnerTeam'] ?? ''),
            'season' => (string) ($data['season'] ?? ''),
            'series' => $data['series'] ?? [],
            'current_batsmen' => $data['current_batsmen'] ?? [],
            'current_bowler' => $data['current_bowler'] ?? [],
        ];
    }

    public function mapStatus(string $apiStatus, bool $matchStarted = false, bool $matchEnded = false): string
    {
        $status = strtolower(trim($apiStatus));

        // 1. Abandoned / Cancelled / No Result
        if (str_contains($status, 'abandon') || str_contains($status, 'cancel') || str_contains($status, 'no result')) {
            return 'abandoned';
        }

        // 2. Active in-game / live text indicators
        $isLiveText = str_contains($status, 'need ') ||
            str_contains($status, 'opt to') ||
            str_contains($status, 'elected to') ||
            str_contains($status, 'session') ||
            str_contains($status, 'day ') ||
            str_contains($status, 'break') ||
            str_contains($status, 'stump') ||
            str_contains($status, 'tea') ||
            str_contains($status, 'lunch') ||
            str_contains($status, 'delay') ||
            str_contains($status, 'trail') ||
            str_contains($status, 'lead') ||
            str_contains($status, 'target') ||
            str_contains($status, 'progress') ||
            str_contains($status, 'live') ||
            str_contains($status, 'innings break') ||
            str_contains($status, 'drinks');

        // 3. Definitive match completed indicators
        $isCompletedText = str_contains($status, 'won by') ||
            str_contains($status, 'won the match') ||
            str_contains($status, ' won') ||
            str_starts_with($status, 'won') ||
            str_contains($status, 'beat') ||
            str_contains($status, 'tied') ||
            str_contains($status, 'drawn') ||
            str_contains($status, 'conceded');

        if ($isCompletedText) {
            return 'completed';
        }

        if ($isLiveText) {
            return 'live';
        }

        // 4. Scheduled / Not started indicators
        if (
            str_contains($status, 'not start') ||
            str_contains($status, 'upcoming') ||
            str_contains($status, 'scheduled') ||
            str_contains($status, 'starts at') ||
            str_contains($status, 'preview')
        ) {
            return 'scheduled';
        }

        // 5. If the match ended flag is true
        if ($matchEnded) {
            return 'completed';
        }

        // 6. If match has started
        if ($matchStarted) {
            return 'live';
        }

        return 'scheduled';
    }

    public function findMatchById(array $matches, string $matchId): ?array
    {
        foreach ($matches as $match) {
            if ((string) $match['id'] === (string) $matchId) {
                return $match;
            }
        }
        return null;
    }

    public function validateApiKey(): array
    {
        if ($this->provider === 'local') {
            try {
                $response = Http::timeout(3)->get("{$this->localUrl}/matches");
                if ($response->successful()) {
                    return [
                        'valid' => true,
                        'message' => 'Live Cricket Local API is connected (No Rate Limit)'
                    ];
                }
            } catch (\Throwable $e) {
                return [
                    'valid' => false,
                    'message' => 'Cannot connect to local Cricket API: ' . $e->getMessage()
                ];
            }
        }

        $response = $this->get('currentMatches', ['offset' => 0], 0, $this->cacheKey('api_health_check'));

        if (isset($response['error'])) {
            return ['valid' => false, 'message' => $response['error']];
        }

        return ['valid' => true, 'message' => 'API key is valid'];
    }

    public function getCachedMatches(): array
    {
        return Cache::get($this->cacheKey('current_matches'), []);
    }

    public function clearMatchCache(?string $matchId = null): void
    {
        if ($this->provider !== 'local') {
            $cooldownKey = $this->cacheKey('manual_refresh_cooldown');
            if (Cache::has($cooldownKey)) {
                return;
            }
            $cooldown = (int) config('services.cricket.refresh_cooldown', 300);
            Cache::put($cooldownKey, true, max(60, $cooldown));
        }

        if ($matchId) {
            Cache::forget($this->cacheKey("match_{$matchId}"));
            Cache::forget($this->cacheKey("scorecard_{$matchId}"));
        } else {
            Cache::forget($this->cacheKey('current_matches'));
            Cache::forget($this->cacheKey('all_matches'));
        }
    }

    public function getCacheTtl(): array
    {
        return [
            'current_matches' => $this->currentMatchesTtl,
            'match_detail' => $this->matchDetailTtl,
            'scorecard' => $this->scorecardTtl,
        ];
    }
}
