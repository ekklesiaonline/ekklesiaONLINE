<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * Provides parish eligibility checks, public-safe formatting, and
 * accent/punctuation-insensitive search for self-registration.
 */
class RegistrationParishLookupService
{
    public const INLINE_PRELOAD_THRESHOLD = 25;
    public const DEFAULT_SEARCH_LIMIT = 20;
    public const MAX_SEARCH_LIMIT = 25;
    public const MIN_QUERY_CHARS = 2;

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
     * Inline-preload parishes only for small/test directories; large directories
     * use the AJAX search endpoint instead of embedding ~1 MB in HTML.
     *
     * @return list<array<string, mixed>>
     */
    public function getInitialParishesForView(): array
    {
        if ($this->countEligibleParishes() > self::INLINE_PRELOAD_THRESHOLD) {
            return [];
        }

        $builder = $this->baseParishBuilder();
        $builder->orderBy('p.name', 'ASC');
        if ($this->hasHierarchyTables()) {
            $builder->orderBy('d.name', 'ASC');
        }

        $rows = $builder->get()->getResultArray();

        return $this->formatItems($rows);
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
        $street = trim((string) ($parish['street'] ?? ''));
        $city = trim((string) ($parish['city'] ?? ''));
        $state = trim((string) ($parish['state'] ?? ''));
        $county = trim((string) ($parish['county'] ?? ''));
        $zip = trim((string) ($parish['zip'] ?? ''));
        $dioceseName = trim((string) ($parish['diocese_name'] ?? ''));
        $provinceName = trim((string) ($parish['province_name'] ?? ''));

        $location = $this->buildLocation($city, $state, $county);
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
     * @return array{parishes: list<array<string, mixed>>, total_matches: int, truncated: bool, min_chars: int}
     */
    public function search(string $query, ?int $dioceseId = null, int $limit = self::DEFAULT_SEARCH_LIMIT): array
    {
        $limit = max(1, min($limit, self::MAX_SEARCH_LIMIT));
        $query = mb_substr(trim($query), 0, 100);
        $dioceseId = ($dioceseId !== null && $dioceseId > 0) ? $dioceseId : null;

        $normalizedQuery = self::normalizeText($query);
        $queryDigits = self::normalizeDigits($query);
        $isUeidLike = $query !== '' && preg_match('/^[\d\-\s]+$/', $query) === 1 && strlen($queryDigits) >= 2;

        if ($dioceseId === null && $normalizedQuery === '') {
            if ($this->countEligibleParishes() <= self::INLINE_PRELOAD_THRESHOLD) {
                $rows = $this->baseParishBuilder()
                    ->orderBy('p.name', 'ASC')
                    ->get()
                    ->getResultArray();
                $totalMatches = count($rows);
                $sliced = array_slice($rows, 0, $limit);

                return [
                    'parishes'      => $this->formatItems($sliced),
                    'total_matches' => $totalMatches,
                    'truncated'     => $totalMatches > $limit,
                    'min_chars'     => self::MIN_QUERY_CHARS,
                ];
            }

            return [
                'parishes'      => [],
                'total_matches' => 0,
                'truncated'     => false,
                'min_chars'     => self::MIN_QUERY_CHARS,
            ];
        }

        if ($dioceseId === null && ! $isUeidLike && mb_strlen($normalizedQuery) < self::MIN_QUERY_CHARS) {
            return [
                'parishes'      => [],
                'total_matches' => 0,
                'truncated'     => false,
                'min_chars'     => self::MIN_QUERY_CHARS,
            ];
        }

        $rows = $this->baseParishBuilder($dioceseId)->get()->getResultArray();

        if ($normalizedQuery === '') {
            usort($rows, static function (array $a, array $b): int {
                return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''))
                    ?: strcasecmp((string) ($a['city'] ?? ''), (string) ($b['city'] ?? ''))
                    ?: ((int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));
            });

            $totalMatches = count($rows);
            $sliced = array_slice($rows, 0, $limit);

            return [
                'parishes'      => $this->formatItems($sliced),
                'total_matches' => $totalMatches,
                'truncated'     => $totalMatches > $limit,
                'min_chars'     => self::MIN_QUERY_CHARS,
            ];
        }

        $tokens = array_values(array_filter(explode(' ', $normalizedQuery), static fn(string $token): bool => $token !== ''));
        $scored = [];

        foreach ($rows as $row) {
            $normName = self::normalizeText((string) ($row['name'] ?? ''));
            $normCity = self::normalizeText((string) ($row['city'] ?? ''));
            $normState = self::normalizeText((string) ($row['state'] ?? ''));
            $normCounty = self::normalizeText((string) ($row['county'] ?? ''));
            $normStreet = self::normalizeText((string) ($row['street'] ?? ''));
            $normZip = self::normalizeText((string) ($row['zip'] ?? ''));
            $normDiocese = self::normalizeText((string) ($row['diocese_name'] ?? ''));
            $normProvince = self::normalizeText((string) ($row['province_name'] ?? ''));
            $ueidDigits = self::normalizeDigits((string) ($row['parish_ueid'] ?? ''));
            $stateCode = self::stateCodeFor($normState);

            $haystack = trim(implode(' ', array_filter([
                $normName,
                $normCity,
                $normState,
                $stateCode,
                $normCounty,
                $normStreet,
                $normZip,
                $normDiocese,
                $normProvince,
                $ueidDigits,
            ], static fn(string $part): bool => $part !== '')));
            $wordSet = $this->wordSetFor($haystack);

            $allTokensMatch = true;
            foreach ($tokens as $token) {
                if (! $this->matchesToken($token, $haystack, $wordSet)) {
                    $allTokensMatch = false;
                    break;
                }
            }

            $ueidPartialMatch = $isUeidLike && $ueidDigits !== '' && str_contains($ueidDigits, $queryDigits);
            if (! $allTokensMatch && ! $ueidPartialMatch) {
                continue;
            }

            $score = $this->scoreMatch(
                $normalizedQuery,
                $queryDigits,
                $tokens,
                $normName,
                $normCity,
                trim($normState . ' ' . $stateCode),
                $normCounty,
                $normStreet,
                $normZip,
                $normDiocese,
                $ueidDigits,
                $isUeidLike
            );

            $scored[] = [
                'score' => $score,
                'row'   => $row,
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            $rowA = $a['row'];
            $rowB = $b['row'];

            return strcasecmp((string) ($rowA['name'] ?? ''), (string) ($rowB['name'] ?? ''))
                ?: strcasecmp((string) ($rowA['city'] ?? ''), (string) ($rowB['city'] ?? ''))
                ?: strcasecmp((string) ($rowA['diocese_name'] ?? ''), (string) ($rowB['diocese_name'] ?? ''))
                ?: ((int) ($rowA['id'] ?? 0) <=> (int) ($rowB['id'] ?? 0));
        });

        $totalMatches = count($scored);
        $topRows = array_map(
            static fn(array $entry): array => $entry['row'],
            array_slice($scored, 0, $limit)
        );

        return [
            'parishes'      => $this->formatItems($topRows),
            'total_matches' => $totalMatches,
            'truncated'     => $totalMatches > $limit,
            'min_chars'     => self::MIN_QUERY_CHARS,
        ];
    }

    /**
     * Lowercase UTF-8, fold diacritics, and strip punctuation so variants like
     * "St. John's" and "St Johns" or "Transfiguración" and "transfiguracion" match.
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

        return trim($value);
    }

    public static function normalizeDigits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    public static function stateCodeFor(string $normalizedState): string
    {
        return self::US_STATE_TO_CODE[$normalizedState] ?? '';
    }

    private function baseParishBuilder(?int $dioceseId = null): BaseBuilder
    {
        $fields = $this->parishFields();
        $select = ['p.id', 'p.name', 'p.parish_ueid'];

        foreach (['diocese_id', 'street', 'city', 'state', 'county', 'zip'] as $col) {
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

    private function buildLocation(string $city, string $state, string $county): string
    {
        if ($city !== '' && $state !== '') {
            return $city . ', ' . $state;
        }
        if ($city !== '' && $county !== '' && mb_strtolower($county) !== mb_strtolower($city)) {
            return $city . ', ' . $county;
        }
        if ($city !== '') {
            return $city;
        }
        if ($county !== '' && $state !== '') {
            return $county . ', ' . $state;
        }
        if ($county !== '') {
            return $county;
        }

        return $state;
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

        if (in_array($token, self::US_STATE_TO_CODE, true)) {
            return isset($wordSet[$token]);
        }

        if (str_contains($haystack, $token)) {
            return true;
        }

        if (mb_strlen($token) >= 4 && str_ends_with($token, 's')) {
            return isset($wordSet[mb_substr($token, 0, -1)]);
        }

        return false;
    }

    /**
     * @param list<string> $tokens
     */
    private function scoreMatch(
        string $normalizedQuery,
        string $queryDigits,
        array $tokens,
        string $normName,
        string $normCity,
        string $normState,
        string $normCounty,
        string $normStreet,
        string $normZip,
        string $normDiocese,
        string $ueidDigits,
        bool $isUeidLike
    ): int {
        if ($queryDigits !== '' && $ueidDigits !== '' && $ueidDigits === $queryDigits) {
            return 1000;
        }

        if ($normName === $normalizedQuery) {
            return 800;
        }

        if ($normalizedQuery !== '' && str_starts_with($normName, $normalizedQuery)) {
            return 600;
        }

        $allTokensInName = true;
        foreach ($tokens as $token) {
            if (! str_contains($normName, $token)) {
                $allTokensInName = false;
                break;
            }
        }
        if ($allTokensInName) {
            return 400;
        }

        if ($tokens !== [] && str_contains($normName, $tokens[0])) {
            $geoDioceseHaystack = trim(implode(' ', [$normCity, $normState, $normCounty, $normStreet, $normZip, $normDiocese]));
            $remainingMatchGeo = true;
            foreach (array_slice($tokens, 1) as $token) {
                if (! str_contains($normName, $token) && ! str_contains($geoDioceseHaystack, $token)) {
                    $remainingMatchGeo = false;
                    break;
                }
            }
            if ($remainingMatchGeo) {
                return str_starts_with($normName, $tokens[0]) ? 300 : 250;
            }
        }

        if ($isUeidLike && $ueidDigits !== '' && str_contains($ueidDigits, $queryDigits)) {
            return 150;
        }

        return 100;
    }
}
