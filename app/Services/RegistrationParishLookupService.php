<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use Config\Services;

/**
 * Provides parish eligibility checks, public-safe formatting, and
 * accent/punctuation/abbreviation-aware search for self-registration.
 */
class RegistrationParishLookupService
{
    public const INLINE_PRELOAD_THRESHOLD = 25;
    public const DEFAULT_SEARCH_LIMIT = 20;
    public const MAX_SEARCH_LIMIT = 25;
    public const MIN_QUERY_CHARS = 2;
    public const MIN_NUMERIC_DIGITS = 3;
    private const INDEX_CACHE_TTL_SECONDS = 300;
    // Bump whenever the cached index shape or formatItem() output changes so a
    // warm cache surviving a deploy never serves entries built by older code.
    private const INDEX_CACHE_VERSION = 'v4';
    private const ADDRESS_COLUMNS = ['street', 'city', 'state', 'county', 'zip'];

    private const US_STATE_TO_CODE = [
        'alabama'                  => 'al',
        'alaska'                   => 'ak',
        'arizona'                  => 'az',
        'arkansas'                 => 'ar',
        'california'               => 'ca',
        'colorado'                 => 'co',
        'connecticut'              => 'ct',
        'delaware'                 => 'de',
        'district of columbia'     => 'dc',
        'florida'                  => 'fl',
        'georgia'                  => 'ga',
        'hawaii'                   => 'hi',
        'idaho'                    => 'id',
        'illinois'                 => 'il',
        'indiana'                  => 'in',
        'iowa'                     => 'ia',
        'kansas'                   => 'ks',
        'kentucky'                 => 'ky',
        'louisiana'                => 'la',
        'maine'                    => 'me',
        'maryland'                 => 'md',
        'massachusetts'            => 'ma',
        'michigan'                 => 'mi',
        'minnesota'                => 'mn',
        'mississippi'              => 'ms',
        'missouri'                 => 'mo',
        'montana'                  => 'mt',
        'nebraska'                 => 'ne',
        'nevada'                   => 'nv',
        'new hampshire'            => 'nh',
        'new jersey'               => 'nj',
        'new mexico'               => 'nm',
        'new york'                 => 'ny',
        'north carolina'           => 'nc',
        'north dakota'             => 'nd',
        'ohio'                     => 'oh',
        'oklahoma'                 => 'ok',
        'oregon'                   => 'or',
        'pennsylvania'             => 'pa',
        'rhode island'             => 'ri',
        'south carolina'           => 'sc',
        'south dakota'             => 'sd',
        'tennessee'                => 'tn',
        'texas'                    => 'tx',
        'utah'                     => 'ut',
        'vermont'                  => 'vt',
        'virginia'                 => 'va',
        'washington'               => 'wa',
        'west virginia'            => 'wv',
        'wisconsin'                => 'wi',
        'wyoming'                  => 'wy',
        'puerto rico'              => 'pr',
        'virgin islands'           => 'vi',
        'guam'                     => 'gu',
        'american samoa'           => 'as',
        'northern mariana islands' => 'mp',
    ];

    private BaseConnection $db;

    /** @var list<string>|null */
    private ?array $cachedParishFields = null;

    private ?bool $cachedHasHierarchyTables = null;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * Whether a parish ID is active, non-deleted, and has a complete hierarchy.
     */
    public function isValidForRegistration(int $parishId): bool
    {
        if ($parishId <= 0) {
            return false;
        }

        $row = $this->baseParishBuilder()
            ->where('p.id', $parishId)
            ->limit(1)
            ->get()
            ->getRow();

        return $row !== null;
    }

    /**
     * Find a single eligible parish by primary ID, formatted for display.
     *
     * @return array<string, mixed>|null
     */
    public function findValidById(int $parishId): ?array
    {
        if ($parishId <= 0) {
            return null;
        }

        $row = $this->baseParishBuilder()
            ->where('p.id', $parishId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return is_array($row) ? $this->formatItem($row) : null;
    }

    /**
     * Find a single eligible parish by its opaque public_token.
     *
     * @return array<string, mixed>|null
     */
    public function findValidByPublicToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '' || preg_match('/^[a-zA-Z0-9]{16,64}$/', $token) !== 1) {
            return null;
        }

        if (! in_array('public_token', $this->parishFields(), true)) {
            return null;
        }

        $row = $this->baseParishBuilder()
            ->where('p.public_token', $token)
            ->limit(1)
            ->get()
            ->getRowArray();

        return is_array($row) ? $this->formatItem($row) : null;
    }

    /**
     * Count parishes eligible for registration.
     */
    public function countEligibleParishes(): int
    {
        $fields = $this->parishFields();
        $builder = $this->db->table('parish p')->select('p.id');

        if ($this->hasHierarchyTables()) {
            $builder->join('diocese d', 'd.id = p.diocese_id', 'inner')
                ->join('province pr', 'pr.id = d.province_id', 'inner');
        }

        if (in_array('deleted_at', $fields, true)) {
            $builder->where('p.deleted_at', null);
        }
        if (in_array('is_active', $fields, true)) {
            $builder->where('p.is_active', 1);
        }

        return (int) $builder->countAllResults();
    }

    /**
     * Inline-preload parishes only for small/test directories in a single query;
     * large directories use the AJAX search endpoint instead of embedding ~1 MB in HTML.
     *
     * @return list<array<string, mixed>>
     */
    public function getInitialParishesForView(): array
    {
        $builder = $this->baseParishBuilder();
        $builder->orderBy('p.name', 'ASC');
        if ($this->hasHierarchyTables()) {
            $builder->orderBy('d.name', 'ASC');
        }
        $builder->limit(self::INLINE_PRELOAD_THRESHOLD + 1);

        $rows = $builder->get()->getResultArray();
        if (count($rows) > self::INLINE_PRELOAD_THRESHOLD) {
            return [];
        }

        $items = [];
        foreach ($rows as $row) {
            $item = $this->formatItem($row);
            $item['search_groups'] = $this->addressGroupTerms($row);
            $items[] = $item;
        }

        return $items;
    }

    /**
     * Normalized search text for each address group (physical, mailing), with
     * postal aliases for recognized US state names. Groups are matched one at a
     * time so a query never pairs, say, a physical city with a mailing ZIP. Only
     * a blank country is borrowed from the other group.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function addressGroupTerms(array $row): array
    {
        $groups = [];
        foreach (['' => 'mailing_', 'mailing_' => ''] as $own => $other) {
            $parts = [];
            foreach (self::ADDRESS_COLUMNS as $col) {
                $value = self::normalizeText((string) ($row[$own . $col] ?? ''));
                if ($value === '') {
                    continue;
                }
                $parts[$value] = true;
                if ($col === 'state') {
                    $code = self::stateCodeFor($value);
                    if ($code !== '') {
                        $parts[$code] = true;
                    }
                }
            }
            if ($parts === []) {
                continue;
            }

            $country = self::normalizeText((string) ($row[$own . 'country'] ?? ''));
            if ($country === '') {
                $country = self::normalizeText((string) ($row[$other . 'country'] ?? ''));
            }
            if ($country !== '') {
                $parts[$country] = true;
            }

            $groups[implode(' ', array_keys($parts))] = true;
        }

        if ($groups === []) {
            $country = self::normalizeText((string) ($row['country'] ?? ''));
            if ($country === '') {
                $country = self::normalizeText((string) ($row['mailing_country'] ?? ''));
            }

            return [$country];
        }

        return array_keys($groups);
    }

    /**
     * List dioceses that contain at least one eligible parish.
     *
     * @return list<array{id: int, name: string, province_name: string}>
     */
    public function getDioceseOptions(): array
    {
        if (! $this->hasHierarchyTables()) {
            return [];
        }

        $cacheKey = 'reg_parish_dioceses_v2_' . md5($this->directoryFingerprint());
        $cached = $this->cacheGet($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $fields = $this->parishFields();
        $builder = $this->db->table('parish p')
            ->select('d.id, d.name, pr.name AS province_name')
            ->join('diocese d', 'd.id = p.diocese_id', 'inner')
            ->join('province pr', 'pr.id = d.province_id', 'inner');

        if (in_array('deleted_at', $fields, true)) {
            $builder->where('p.deleted_at', null);
        }
        if (in_array('is_active', $fields, true)) {
            $builder->where('p.is_active', 1);
        }

        $rows = $builder
            ->groupBy('d.id, d.name, pr.name')
            ->orderBy('d.name', 'ASC')
            ->get()
            ->getResultArray();

        $options = [];
        foreach ($rows as $row) {
            $options[] = [
                'id'            => (int) ($row['id'] ?? 0),
                'name'          => trim((string) ($row['name'] ?? '')),
                'province_name' => trim((string) ($row['province_name'] ?? '')),
            ];
        }

        $this->cacheSave($cacheKey, $options, self::INDEX_CACHE_TTL_SECONDS);

        return $options;
    }

    /**
     * Format raw parish rows into public-safe lookup items.
     *
     * @param list<array<string, mixed>> $parishes
     * @return list<array<string, mixed>>
     */
    public function formatItems(array $parishes): array
    {
        $items = [];
        foreach ($parishes as $parish) {
            $items[] = $this->formatItem($parish);
        }

        return $items;
    }

    /**
     * Format a single raw parish row into a public-safe lookup item.
     *
     * @param array<string, mixed> $parish
     * @return array<string, mixed>
     */
    public function formatItem(array $parish): array
    {
        $name = trim((string) ($parish['name'] ?? ''));
        $parishUeid = trim((string) ($parish['parish_ueid'] ?? ''));

        // Pick one address group as a whole; never mix physical and mailing fields.
        $hasPhysical = false;
        foreach (['street', 'city', 'state', 'county', 'zip'] as $col) {
            if (trim((string) ($parish[$col] ?? '')) !== '') {
                $hasPhysical = true;
                break;
            }
        }
        $prefix = $hasPhysical ? '' : 'mailing_';

        $street = trim((string) ($parish[$prefix . 'street'] ?? ''));
        $city = trim((string) ($parish[$prefix . 'city'] ?? ''));
        $state = trim((string) ($parish[$prefix . 'state'] ?? ''));
        $county = trim((string) ($parish[$prefix . 'county'] ?? ''));
        $zip = trim((string) ($parish[$prefix . 'zip'] ?? ''));

        $country = trim((string) ($parish['country'] ?? ''));
        if (! $hasPhysical) {
            $mailingCountry = trim((string) ($parish['mailing_country'] ?? ''));
            if ($mailingCountry !== '') {
                $country = $mailingCountry;
            }
        }
        $dioceseName = trim((string) ($parish['diocese_name'] ?? ''));
        $provinceName = trim((string) ($parish['province_name'] ?? ''));

        $location = $this->buildLocation($city, $state, $county, $country, $dioceseName);
        $addressLine = $this->buildAddressLine($street, $location, $zip);
        $label = $this->buildLabel($name, $location, $dioceseName, $parishUeid);

        return [
            'id'            => (int) ($parish['id'] ?? 0),
            'name'          => $name,
            'parish_ueid'   => $parishUeid,
            'street'        => $street,
            'city'          => $city,
            'state'         => $state,
            'county'        => $county,
            'zip'           => $zip,
            'country'       => $country,
            'diocese_id'    => isset($parish['diocese_id']) && $parish['diocese_id'] !== '' ? (int) $parish['diocese_id'] : null,
            'diocese_name'  => $dioceseName,
            'province_name' => $provinceName,
            'location'      => $location,
            'address_line'  => $addressLine,
            'label'         => $label,
        ];
    }

    /**
     * Search eligible parishes by query and optional diocese filter.
     *
     * @return array{parishes: list<array<string, mixed>>, total_matches: int, truncated: bool, min_chars: int, min_numeric_digits: int}
     */
    public function search(string $query, ?int $dioceseId = null, int $limit = self::DEFAULT_SEARCH_LIMIT): array
    {
        $limit = max(1, min($limit, self::MAX_SEARCH_LIMIT));
        $query = mb_substr(trim($query), 0, 100);
        $dioceseId = ($dioceseId !== null && $dioceseId > 0) ? $dioceseId : null;

        $normalizedQuery = self::normalizeText($query);
        $queryDigits = self::normalizeDigits($query);
        $isNumericOnly = $query !== '' && preg_match('/^[\d\-\s]+$/', $query) === 1;
        $minUeidDigits = $dioceseId !== null ? 2 : self::MIN_NUMERIC_DIGITS;
        $isUeidLike = $isNumericOnly && strlen($queryDigits) >= $minUeidDigits;

        $index = $this->loadSearchIndex($dioceseId);

        if ($dioceseId === null && $normalizedQuery === '') {
            if (count($index) <= self::INLINE_PRELOAD_THRESHOLD) {
                $items = array_map(
                    static fn(array $entry): array => $entry['item'],
                    array_slice($index, 0, $limit)
                );

                return [
                    'parishes'           => $items,
                    'total_matches'      => count($index),
                    'truncated'          => count($index) > $limit,
                    'min_chars'          => self::MIN_QUERY_CHARS,
                    'min_numeric_digits' => self::MIN_NUMERIC_DIGITS,
                ];
            }

            return [
                'parishes'           => [],
                'total_matches'      => 0,
                'truncated'          => false,
                'min_chars'          => self::MIN_QUERY_CHARS,
                'min_numeric_digits' => self::MIN_NUMERIC_DIGITS,
            ];
        }

        if ($dioceseId === null && ! $isUeidLike && ($isNumericOnly || mb_strlen($normalizedQuery) < self::MIN_QUERY_CHARS)) {
            return [
                'parishes'           => [],
                'total_matches'      => 0,
                'truncated'          => false,
                'min_chars'          => self::MIN_QUERY_CHARS,
                'min_numeric_digits' => self::MIN_NUMERIC_DIGITS,
            ];
        }

        if ($normalizedQuery === '') {
            $filtered = [];
            foreach ($index as $entry) {
                $filtered[] = $entry['item'];
            }

            $totalMatches = count($filtered);

            return [
                'parishes'           => array_slice($filtered, 0, $limit),
                'total_matches'      => $totalMatches,
                'truncated'          => $totalMatches > $limit,
                'min_chars'          => self::MIN_QUERY_CHARS,
                'min_numeric_digits' => self::MIN_NUMERIC_DIGITS,
            ];
        }

        $tokens = array_values(array_filter(explode(' ', $normalizedQuery), static fn(string $token): bool => $token !== ''));
        $scored = [];

        foreach ($index as $entry) {
            $ueidPartialMatch = $isUeidLike && $entry['ueid_digits'] !== '' && str_contains($entry['ueid_digits'], $queryDigits);
            $score = null;

            foreach ($entry['groups'] as $group) {
                $allTokensMatch = true;
                foreach ($tokens as $token) {
                    if (! $this->matchesToken($token, $group['full_haystack'], $group['full_words'])) {
                        $allTokensMatch = false;
                        break;
                    }
                }

                if (! $allTokensMatch && ! $ueidPartialMatch) {
                    continue;
                }

                $groupScore = $this->scoreMatch(
                    $normalizedQuery,
                    $queryDigits,
                    $tokens,
                    $entry,
                    $group,
                    $isUeidLike
                );
                $score = max($score ?? $groupScore, $groupScore);
            }

            if ($score === null) {
                continue;
            }

            $scored[] = [
                'score' => $score,
                'item'  => $entry['item'],
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            $itemA = $a['item'];
            $itemB = $b['item'];

            return strcasecmp((string) $itemA['name'], (string) $itemB['name'])
                ?: strcasecmp((string) $itemA['city'], (string) $itemB['city'])
                ?: strcasecmp((string) $itemA['diocese_name'], (string) $itemB['diocese_name'])
                ?: ((int) $itemA['id'] <=> (int) $itemB['id']);
        });

        $totalMatches = count($scored);
        $topItems = array_map(
            static fn(array $entry): array => $entry['item'],
            array_slice($scored, 0, $limit)
        );

        return [
            'parishes'           => $topItems,
            'total_matches'      => $totalMatches,
            'truncated'          => $totalMatches > $limit,
            'min_chars'          => self::MIN_QUERY_CHARS,
            'min_numeric_digits' => self::MIN_NUMERIC_DIGITS,
        ];
    }

    /**
     * Lowercase UTF-8, fold diacritics, strip punctuation, and normalize "saint" -> "st".
     */
    public static function normalizeText(string $value): string
    {
        $value = mb_strtolower($value, 'UTF-8');

        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($value, \Normalizer::FORM_D);
            if (is_string($normalized)) {
                $value = preg_replace('/\p{Mn}+/u', '', $normalized) ?? $normalized;
            }
        }

        $value = str_replace(["'", '’', '`', '.'], '', $value);
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\bsaint\b/u', 'st', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    public static function normalizeDigits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    /**
     * Postal code for a normalized US state name or code ("texas" or "tx" -> "tx").
     */
    public static function stateCodeFor(string $normalizedState): string
    {
        if (isset(self::US_STATE_TO_CODE[$normalizedState])) {
            return self::US_STATE_TO_CODE[$normalizedState];
        }

        return in_array($normalizedState, self::US_STATE_TO_CODE, true) ? $normalizedState : '';
    }

    /**
     * @return array<string, string>
     */
    public static function stateCodes(): array
    {
        return self::US_STATE_TO_CODE;
    }

    /**
     * Load pre-normalized search index, cached per directory fingerprint and
     * diocese so diocesan searches read only that diocese's entries.
     *
     * @return list<array<string, mixed>>
     */
    private function loadSearchIndex(?int $dioceseId = null): array
    {
        $cacheKey = 'reg_parish_idx_' . self::INDEX_CACHE_VERSION . '_' . ($dioceseId ?? 'all') . '_' . md5($this->directoryFingerprint());
        $cached = $this->cacheGet($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $builder = $this->baseParishBuilder($dioceseId);
        $builder->orderBy('p.name', 'ASC');
        if ($this->hasHierarchyTables()) {
            $builder->orderBy('d.name', 'ASC');
        }
        $builder->orderBy('p.id', 'ASC');

        $rows = $builder->get()->getResultArray();
        $index = [];

        foreach ($rows as $row) {
            $item = $this->formatItem($row);

            $normName = self::normalizeText($item['name']);
            $commonGeo = array_filter([
                self::normalizeText($item['diocese_name']),
                self::normalizeText($item['province_name']),
            ], static fn(string $part): bool => $part !== '');
            $ueidDigits = self::normalizeDigits($item['parish_ueid']);

            $groups = [];
            foreach ($this->addressGroupTerms($row) as $addressTerms) {
                $geoHaystack = trim(implode(' ', array_filter(
                    [$addressTerms, ...$commonGeo],
                    static fn(string $part): bool => $part !== ''
                )));
                $fullHaystack = trim(implode(' ', array_filter(
                    [$normName, $geoHaystack, $ueidDigits],
                    static fn(string $part): bool => $part !== ''
                )));

                $groups[] = [
                    'geo_haystack'  => $geoHaystack,
                    'geo_words'     => $this->wordSetFor($geoHaystack),
                    'full_haystack' => $fullHaystack,
                    'full_words'    => $this->wordSetFor($fullHaystack),
                ];
            }

            $index[] = [
                'item'        => $item,
                'diocese_id'  => (int) ($item['diocese_id'] ?? 0),
                'norm_name'   => $normName,
                'name_words'  => $this->wordSetFor($normName),
                'groups'      => $groups,
                'ueid_digits' => $ueidDigits,
                'state_code'  => self::stateCodeFor(self::normalizeText($item['state'])),
            ];
        }

        // Diocese IDs come from public input; never cache an empty scoped index so
        // unknown IDs cannot fill the cache.
        if ($index !== [] || $dioceseId === null) {
            $this->cacheSave($cacheKey, $index, self::INDEX_CACHE_TTL_SECONDS);
        }

        return $index;
    }

    private function directoryFingerprint(): string
    {
        $fields = $this->parishFields();
        $selectParts = ['COUNT(*) AS total_cnt'];

        if (in_array('is_active', $fields, true)) {
            $selectParts[] = 'SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_cnt';
        }
        if (in_array('deleted_at', $fields, true)) {
            $selectParts[] = 'SUM(CASE WHEN deleted_at IS NULL THEN 1 ELSE 0 END) AS live_cnt';
        }
        if (in_array('updated_at', $fields, true)) {
            $selectParts[] = 'MAX(updated_at) AS max_updated';
        }

        $parishStats = $this->db->table('parish')
            ->select(implode(', ', $selectParts), false)
            ->get()
            ->getRowArray() ?? [];

        $dioceseStats = [];
        if ($this->hasHierarchyTables()) {
            $dParts = ['COUNT(*) AS total_cnt'];
            try {
                if (in_array('updated_at', $this->db->getFieldNames('diocese'), true)) {
                    $dParts[] = 'MAX(updated_at) AS max_updated';
                }
            } catch (\Throwable) {
            }
            $dioceseStats = $this->db->table('diocese')
                ->select(implode(', ', $dParts), false)
                ->get()
                ->getRowArray() ?? [];
        }

        return json_encode([
            'db'       => $this->db->getDatabase(),
            'prefix'   => $this->db->getPrefix(),
            'parish'   => $parishStats,
            'diocese'  => $dioceseStats,
            'hier'     => $this->hasHierarchyTables(),
        ]) ?: 'default';
    }

    private function baseParishBuilder(?int $dioceseId = null): BaseBuilder
    {
        $fields = $this->parishFields();
        $select = ['p.id', 'p.name', 'p.parish_ueid'];

        $optionalCols = [
            'diocese_id',
            'street',
            'city',
            'state',
            'county',
            'zip',
            'country',
            'mailing_street',
            'mailing_city',
            'mailing_state',
            'mailing_county',
            'mailing_zip',
            'mailing_country',
        ];
        foreach ($optionalCols as $col) {
            if (in_array($col, $fields, true)) {
                $select[] = 'p.' . $col;
            }
        }

        $builder = $this->db->table('parish p');

        if ($this->hasHierarchyTables()) {
            $select[] = 'd.name AS diocese_name';
            $select[] = 'pr.name AS province_name';
            $builder->join('diocese d', 'd.id = p.diocese_id', 'inner')
                ->join('province pr', 'pr.id = d.province_id', 'inner');
        }

        $builder->select(implode(', ', $select));

        if (in_array('deleted_at', $fields, true)) {
            $builder->where('p.deleted_at', null);
        }
        if (in_array('is_active', $fields, true)) {
            $builder->where('p.is_active', 1);
        }
        if ($dioceseId !== null && $dioceseId > 0 && in_array('diocese_id', $fields, true)) {
            $builder->where('p.diocese_id', $dioceseId);
        }

        return $builder;
    }

    /**
     * @return list<string>
     */
    private function parishFields(): array
    {
        if ($this->cachedParishFields !== null) {
            return $this->cachedParishFields;
        }

        try {
            $fields = $this->db->getFieldNames('parish');
            $this->cachedParishFields = is_array($fields) ? array_values($fields) : [];
        } catch (\Throwable) {
            $this->cachedParishFields = [];
        }

        return $this->cachedParishFields;
    }

    private function hasHierarchyTables(): bool
    {
        if ($this->cachedHasHierarchyTables !== null) {
            return $this->cachedHasHierarchyTables;
        }

        $this->cachedHasHierarchyTables = $this->db->tableExists('diocese') && $this->db->tableExists('province');

        return $this->cachedHasHierarchyTables;
    }

    private function buildLocation(string $city, string $state, string $county, string $country = '', string $dioceseName = ''): string
    {
        $base = '';
        if ($city !== '' && $state !== '') {
            $base = $city . ', ' . $state;
        } elseif ($city !== '' && $county !== '' && mb_strtolower($county) !== mb_strtolower($city)) {
            $base = $city . ', ' . $county;
        } elseif ($city !== '') {
            $base = $city;
        } elseif ($county !== '' && $state !== '') {
            $base = $county . ', ' . $state;
        } elseif ($county !== '') {
            $base = $county;
        } else {
            $base = $state;
        }

        if ($country !== '') {
            $normCountry = self::normalizeText($country);
            $isUsDefault = in_array($normCountry, ['united states', 'united states of america', 'usa', 'us'], true);
            $sameAsState = $state !== '' && $normCountry === self::normalizeText($state);
            $sameAsDiocese = $dioceseName !== '' && $normCountry === self::normalizeText($dioceseName);

            if (! $isUsDefault && ! $sameAsState && ! $sameAsDiocese) {
                $base = $base !== '' ? ($base . ', ' . $country) : $country;
            }
        }

        return $base;
    }

    private function buildAddressLine(string $street, string $location, string $zip): string
    {
        $parts = array_values(array_filter([$street, $location], static fn(string $p): bool => $p !== ''));
        $line = implode(', ', $parts);

        if ($zip !== '') {
            $line = $line !== '' ? ($line . ' ' . $zip) : $zip;
        }

        return $line;
    }

    private function buildLabel(string $name, string $location, string $dioceseName, string $parishUeid): string
    {
        $label = $name;

        if ($location !== '') {
            $label .= ' — ' . $location;
        }

        if ($dioceseName !== '') {
            $label .= ' (' . $dioceseName . ')';
        }

        if ($location === '' && $dioceseName === '' && $parishUeid !== '') {
            $label .= ' [' . $parishUeid . ']';
        }

        return $label;
    }

    /**
     * @return array<string, true>
     */
    private function wordSetFor(string $normalized): array
    {
        if ($normalized === '') {
            return [];
        }

        $set = [];
        foreach (explode(' ', $normalized) as $word) {
            if ($word !== '') {
                $set[$word] = true;
            }
        }

        return $set;
    }

    /**
     * @param array<string, true> $wordSet
     */
    private function matchesToken(string $token, string $haystack, array $wordSet): bool
    {
        if ($token === '') {
            return true;
        }

        if (mb_strlen($token) <= 2) {
            // Exact word (e.g. state codes like "MA") or word prefix (e.g. "Jo" -> "Johns").
            // Prefix-only avoids mid-word false positives such as "ma" in "alabama".
            if (isset($wordSet[$token])) {
                return true;
            }
            foreach ($wordSet as $word => $_) {
                if (str_starts_with((string) $word, $token)) {
                    return true;
                }
            }

            return false;
        }

        if (str_contains($haystack, $token)) {
            return true;
        }

        if (mb_strlen($token) >= 4 && str_ends_with($token, 's')) {
            return isset($wordSet[substr($token, 0, -1)]);
        }

        return false;
    }

    /**
     * @param list<string>         $tokens
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $group
     */
    private function scoreMatch(
        string $normalizedQuery,
        string $queryDigits,
        array $tokens,
        array $entry,
        array $group,
        bool $isUeidLike
    ): int {
        $ueidDigits = (string) $entry['ueid_digits'];
        $normName = (string) $entry['norm_name'];
        $nameWords = $entry['name_words'];
        $geoHaystack = (string) $group['geo_haystack'];
        $geoWords = $group['geo_words'];

        if ($queryDigits !== '' && $ueidDigits !== '' && $ueidDigits === $queryDigits) {
            return 1000;
        }

        if ($normName === $normalizedQuery) {
            return 800;
        }

        // Exact US state-code query (e.g. "CA") outranks name-prefix hits like "Calvary".
        $stateCode = (string) ($entry['state_code'] ?? '');
        if ($stateCode !== '' && $normalizedQuery === $stateCode) {
            return 700;
        }

        if ($normalizedQuery !== '' && str_starts_with($normName, $normalizedQuery)) {
            return 600;
        }

        $nameMatchCount = 0;
        $hasNamePrefixOrExactWord = false;
        $allRemainingMatchNameOrGeo = true;

        foreach ($tokens as $token) {
            $inName = $this->matchesToken($token, $normName, $nameWords);
            if ($inName) {
                $nameMatchCount++;
                if (str_starts_with($normName, $token) || isset($nameWords[$token])) {
                    $hasNamePrefixOrExactWord = true;
                }
            } elseif (! $this->matchesToken($token, $geoHaystack, $geoWords)) {
                $allRemainingMatchNameOrGeo = false;
            }
        }

        if ($tokens !== [] && $nameMatchCount === count($tokens)) {
            return 400;
        }

        if ($nameMatchCount >= 1 && $allRemainingMatchNameOrGeo) {
            return $hasNamePrefixOrExactWord ? 320 : 250;
        }

        if ($isUeidLike && $ueidDigits !== '' && str_contains($ueidDigits, $queryDigits)) {
            return 150;
        }

        return 100;
    }

    private function cacheGet(string $key): mixed
    {
        try {
            return Services::cache()->get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    private function cacheSave(string $key, mixed $value, int $ttl): void
    {
        try {
            Services::cache()->save($key, $value, $ttl);
        } catch (\Throwable) {
        }
    }
}
