<?php
/**
 * Exact OEM toner catalog lookup for the Toner Alerts device drill-down.
 */

if (!function_exists('tonerCatalogNormalizeToken')) {
    function tonerCatalogNormalizeToken(string $value): string
    {
        $normalized = preg_replace('/[\s\-\/]+/u', '', strtoupper(trim($value)));
        return is_string($normalized) ? $normalized : '';
    }
}

if (!function_exists('tonerCatalogBrandKey')) {
    function tonerCatalogBrandKey(string $brand): string
    {
        $brands = [
            'HP' => 'HP',
            'HEWLETTPACKARD' => 'HP',
            'KONICA' => 'Konica Minolta',
            'MINOLTA' => 'Konica Minolta',
            'KONICAMINOLTA' => 'Konica Minolta',
            'RICOH' => 'Ricoh',
        ];

        return $brands[tonerCatalogNormalizeToken($brand)] ?? '';
    }
}

if (!function_exists('tonerCatalogModelCandidates')) {
    function tonerCatalogModelCandidates(string $brand, string $model): array
    {
        $modelToken = tonerCatalogNormalizeToken($model);
        if ($modelToken === '') {
            return [];
        }

        $candidates = [$modelToken];
        $prefixes = [
            'HP' => ['HP', 'HEWLETTPACKARD'],
            'Konica Minolta' => ['KONICAMINOLTA', 'KONICA', 'MINOLTA'],
            'Ricoh' => ['RICOH'],
        ];

        foreach ($prefixes[$brand] ?? [] as $prefix) {
            if (strpos($modelToken, $prefix) === 0 && strlen($modelToken) > strlen($prefix)) {
                $candidates[] = substr($modelToken, strlen($prefix));
            }
        }

        if (preg_match_all('/[A-Z]*\d+[A-Z0-9]*/i', $model, $matches)) {
            foreach ($matches[0] as $modelCode) {
                $candidates[] = tonerCatalogNormalizeToken($modelCode);
            }
        }

        return array_values(array_unique(array_filter($candidates)));
    }
}

if (!function_exists('loadTonerCatalog')) {
    function loadTonerCatalog(): ?array
    {
        static $catalogLoaded = false;
        static $catalog = null;

        if ($catalogLoaded) {
            return $catalog;
        }
        $catalogLoaded = true;

        $path = dirname(__DIR__) . '/catalog/oem-toner-catalog.json';
        try {
            $json = @file_get_contents($path);
            if ($json === false) {
                throw new RuntimeException('Catalog file is unavailable');
            }
            $decoded = json_decode($json, true);
            if (!is_array($decoded) || !isset($decoded['brands']) || !is_array($decoded['brands'])) {
                throw new RuntimeException('Catalog file is invalid');
            }
            $catalog = $decoded;
        } catch (Throwable $e) {
            error_log('OEM toner catalog unavailable: ' . $e->getMessage());
        }

        return $catalog;
    }
}

if (!function_exists('loadTonerCatalogCorrections')) {
    function loadTonerCatalogCorrections(): ?array
    {
        static $correctionsLoaded = false;
        static $corrections = null;

        if ($correctionsLoaded) {
            return $corrections;
        }
        $correctionsLoaded = true;

        $path = dirname(__DIR__) . '/catalog/oem-toner-corrections.json';
        try {
            $json = @file_get_contents($path);
            if ($json === false) {
                throw new RuntimeException('Corrections file is unavailable');
            }
            $decoded = json_decode($json, true);
            if (!is_array($decoded) || !is_array($decoded['brands'] ?? null)) {
                throw new RuntimeException('Corrections file is invalid');
            }
            $corrections = $decoded;
        } catch (Throwable $e) {
            error_log('OEM toner catalog corrections unavailable: ' . $e->getMessage());
        }

        return $corrections;
    }
}

if (!function_exists('tonerCatalogCorrectedOptions')) {
    function tonerCatalogCorrectedOptions(string $brandKey, array $candidates): ?array
    {
        $brandData = loadTonerCatalogCorrections()['brands'][$brandKey] ?? null;
        if (!is_array($brandData)) {
            return null;
        }

        foreach ($candidates as $candidate) {
            $modelKey = $brandData['aliases'][$candidate] ?? null;
            $options = is_string($modelKey) ? ($brandData['models'][$modelKey] ?? null) : null;
            if (is_array($options) && $options) {
                return ['alias' => $candidate, 'options' => $options];
            }
        }

        return null;
    }
}

if (!function_exists('tonerCatalogIsDisplayPartNumber')) {
    function tonerCatalogIsDisplayPartNumber(string $brandKey, string $partNumber): bool
    {
        if ($brandKey !== 'HP') {
            return true;
        }

        return preg_match('/^[A-Z]{1,2}\d{3,4}[A-Z]{1,2}$/', strtoupper(trim($partNumber))) === 1;
    }
}

if (!function_exists('tonerCatalogGroupOptions')) {
    function tonerCatalogGroupOptions(array $options, string $brandKey): array
    {
        $colors = [];
        $seen = [];
        foreach ($options as $option) {
            if (!is_array($option) || empty($option['color']) || empty($option['partNumber'])) {
                continue;
            }
            $partNumber = trim((string)$option['partNumber']);
            if (!tonerCatalogIsDisplayPartNumber($brandKey, $partNumber)) {
                continue;
            }
            $color = strtolower(trim((string)$option['color']));
            $dedupeKey = strtoupper($partNumber);
            if (isset($seen[$color][$dedupeKey])) {
                continue;
            }
            $seen[$color][$dedupeKey] = true;
            $colors[$color][] = $option;
        }

        return $colors;
    }
}

if (!function_exists('resolveTonerPartNumbers')) {
    function resolveTonerPartNumbers(string $brand, string $model): array
    {
        $brandKey = tonerCatalogBrandKey($brand);
        $candidates = tonerCatalogModelCandidates($brandKey, $model);
        $result = [
            'matched' => false,
            'brand' => $brandKey ?: trim($brand),
            'model' => trim($model),
            'matchedAliases' => [],
            'colors' => [],
        ];

        $corrected = tonerCatalogCorrectedOptions($brandKey, $candidates);
        if ($corrected !== null) {
            $result['matchedAliases'] = [$corrected['alias']];
            $result['colors'] = tonerCatalogGroupOptions($corrected['options'], $brandKey);
            $result['matched'] = !empty($result['colors']);
            return $result;
        }

        $catalog = loadTonerCatalog();
        $brandData = $catalog['brands'][$brandKey] ?? null;
        if (!$brandData || empty($brandData['aliases']) || empty($brandData['options'])) {
            return $result;
        }

        $matchingCandidates = [];
        foreach ($candidates as $candidate) {
            if (!isset($brandData['aliases'][$candidate])) {
                continue;
            }
            $matchingCandidates[] = $candidate;
        }

        $hasModelCandidate = count(array_filter(
            $matchingCandidates,
            static fn(string $candidate): bool => preg_match('/\D/', $candidate) === 1
        )) > 0;

        $optionIds = [];
        foreach ($matchingCandidates as $candidate) {
            if ($hasModelCandidate && preg_match('/^\d+$/', $candidate) === 1) {
                continue;
            }
            $result['matchedAliases'][] = $candidate;
            foreach ($brandData['aliases'][$candidate] as $optionId) {
                $optionIds[(int)$optionId] = true;
            }
        }

        $options = [];
        foreach (array_keys($optionIds) as $optionId) {
            $option = $brandData['options'][$optionId] ?? null;
            if (is_array($option)) {
                $options[] = $option;
            }
        }

        $result['colors'] = tonerCatalogGroupOptions($options, $brandKey);
        $result['matched'] = !empty($result['colors']);
        return $result;
    }
}

/*
CHANGELOG
2026-11-25 Codex
- Added exact brand/model alias matching for all compatible OEM toner part numbers.
- Added safe catalog loading, option deduplication, and explicit no-match results.
2026-11-30 Codex
- Added independently verified exact corrections for active fleet catalog gaps.
- Prevented generic numeric aliases from contaminating specific models.
- Limited HP drilldown output to complete orderable OEM part numbers.
*/
