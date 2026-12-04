<?php
/**
 * Pure PHP coverage for the OEM toner catalog resolver.
 */

require_once dirname(__DIR__, 2) . '/cms/api/toner-catalog.php';

$failures = [];
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};
$partNumbers = static function (array $result, string $color): array {
    $parts = array_values(array_map(
        static fn(array $option): string => (string)$option['partNumber'],
        $result['colors'][$color] ?? []
    ));
    sort($parts, SORT_NATURAL | SORT_FLAG_CASE);
    return $parts;
};
$allPartNumbers = static function (array $result): array {
    $parts = [];
    foreach ($result['colors'] as $options) {
        foreach ($options as $option) {
            $parts[] = (string)$option['partNumber'];
        }
    }
    sort($parts, SORT_NATURAL | SORT_FLAG_CASE);
    return $parts;
};

$hp = resolveTonerPartNumbers('HP', 'Color LaserJet Enterprise M555dn');
$assert($hp['matched'] === true, 'HP M555dn should match');
$assert($partNumbers($hp, 'black') === ['W2120A', 'W2120X'], 'HP M555dn should return both black yields');
$assert($partNumbers($hp, 'cyan') === ['W2121A', 'W2121X'], 'HP M555dn should return both cyan yields');
$assert($partNumbers($hp, 'magenta') === ['W2123A', 'W2123X'], 'HP M555dn should return both magenta yields');
$assert($partNumbers($hp, 'yellow') === ['W2122A', 'W2122X'], 'HP M555dn should return complete OEM yellow part numbers only');

$hpPrefixed = resolveTonerPartNumbers('Hewlett-Packard', 'HP Color LaserJet Enterprise M555dn');
$assert($hpPrefixed['matched'] === true, 'Brand-prefixed HP model should match exactly after prefix removal');

$konica = resolveTonerPartNumbers('Konica Minolta', 'bizhub C558');
$assert($partNumbers($konica, 'black') === ['TN514K'], 'Konica C558 black part should match');
$assert($partNumbers($konica, 'cyan') === ['TN514C'], 'Konica C558 cyan part should match');
$assert($partNumbers($konica, 'magenta') === ['TN514M'], 'Konica C558 magenta part should match');
$assert($partNumbers($konica, 'yellow') === ['TN514Y'], 'Konica C558 yellow part should match');

$ricoh = resolveTonerPartNumbers('Ricoh', 'MP 4054');
$assert($partNumbers($ricoh, 'black') === ['842126'], 'Ricoh MP 4054 black part should match');

$safetyRow = resolveTonerPartNumbers('Ricoh', '4053');
$assert($safetyRow['matched'] === false, 'Verify-exact-model safety row must not resolve');
$assert(resolveTonerPartNumbers('Unknown', 'M555dn')['matched'] === false, 'Unsupported brand must not cross-match');
$assert(resolveTonerPartNumbers('HP', 'No Such Model')['matched'] === false, 'Unknown model must remain unmatched');

$fleetCases = [
    ['HP', 'HP COLOR LASERJET CP4520 SERIES', ['CE260A', 'CE260X', 'CE261A', 'CE262A', 'CE263A']],
    ['HP', 'HP COLOR LASERJET M452DN', ['CF410A', 'CF410X', 'CF411A', 'CF411X', 'CF412A', 'CF412X', 'CF413A', 'CF413X']],
    ['HP', 'HP COLOR LASERJET M653', ['CF450A', 'CF451A', 'CF452A', 'CF453A', 'CF460X', 'CF461X', 'CF462X', 'CF463X']],
    ['HP', 'HP COLOR LASERJET MFP M476DN', ['CF380A', 'CF380X', 'CF381A', 'CF382A', 'CF383A']],
    ['HP', 'HP COLOR LASERJET MFP M477FDN', ['CF410A', 'CF410X', 'CF411A', 'CF411X', 'CF412A', 'CF412X', 'CF413A', 'CF413X']],
    ['HP', 'HP COLOR LASERJET MFP M477FDW', ['CF410A', 'CF410X', 'CF411A', 'CF411X', 'CF412A', 'CF412X', 'CF413A', 'CF413X']],
    ['HP', 'HP COLOR LASERJET MFP M477FNW', ['CF410A', 'CF410X', 'CF411A', 'CF411X', 'CF412A', 'CF412X', 'CF413A', 'CF413X']],
    ['HP', 'HP COLOR LASERJET PRO M454DN', ['W2020A', 'W2020X', 'W2021A', 'W2021X', 'W2022A', 'W2022X', 'W2023A', 'W2023X']],
    ['HP', 'HP COLOR LASERJET PRO MFP M479FDN', ['W2020A', 'W2020X', 'W2021A', 'W2021X', 'W2022A', 'W2022X', 'W2023A', 'W2023X']],
    ['HP', 'HP COLOR LASERJET PRO MFP M479FDW', ['W2020A', 'W2020X', 'W2021A', 'W2021X', 'W2022A', 'W2022X', 'W2023A', 'W2023X']],
    ['HP', 'HP LASERJET 400 COLOR M451DN', ['CE410A', 'CE410X', 'CE411A', 'CE412A', 'CE413A']],
    ['HP', 'HP LASERJET 400 M401DNE', ['CF280A', 'CF280X']],
    ['HP', 'HP LASERJET 400 M401N', ['CF280A', 'CF280X']],
    ['HP', 'HP LASERJET 400 MFP M425DN', ['CF280A', 'CF280X']],
    ['HP', 'HP LASERJET 500 MFP M525', ['CE255A', 'CE255X']],
    ['HP', 'HP LASERJET M402DN', ['CF226A', 'CF226X']],
    ['HP', 'HP LASERJET M402N', ['CF226A', 'CF226X']],
    ['HP', 'HP LASERJET MFP M426FDN', ['CF226A', 'CF226X']],
    ['HP', 'HP LASERJET P2035N', ['CE505A']],
    ['HP', 'HP LASERJET P2055DN', ['CE505A', 'CE505X']],
    ['HP', 'HP LASERJET P3010 SERIES', ['CE255A', 'CE255X']],
    ['HP', 'HP LASERJET P4015', ['CC364A', 'CC364X']],
    ['HP', 'HP LASERJET PRO M404DN', ['CF258A', 'CF258X']],
    ['KONICA', 'KONICA MINOLTA BIZHUB C284E', ['TN321C', 'TN321K', 'TN321M', 'TN321Y']],
    ['KONICA', 'KONICA MINOLTA BIZHUB C360I', ['TN328C', 'TN328K', 'TN328M', 'TN328Y']],
    ['KONICA', 'KONICA MINOLTA BIZHUB C364E', ['TN321C', 'TN321K', 'TN321M', 'TN321Y']],
    ['KONICA', 'KONICA MINOLTA BIZHUB C4751I', ['AEVK130', 'AEVK230', 'AEVK330', 'AEVK430', 'TNP94C', 'TNP94K', 'TNP94M', 'TNP94Y']],
    ['RICOH', 'RICOH MP 3555', ['842124']],
    ['RICOH', 'RICOH MP 4054', ['842126']],
    ['RICOH', 'RICOH MP C3003', ['841813', '841814', '841815', '841816']],
    ['RICOH', 'RICOH MP C3004EX', ['841813', '841814', '841815', '841816']],
    ['RICOH', 'RICOH MP C3503', ['841813', '841814', '841815', '841816']],
    ['RICOH', 'RICOH MP C401', ['842473', '842474', '842475', '842476']],
];

foreach ($fleetCases as [$brand, $model, $expected]) {
    sort($expected, SORT_NATURAL | SORT_FLAG_CASE);
    $actual = $allPartNumbers(resolveTonerPartNumbers($brand, $model));
    $assert($actual === $expected, "$model should return only its independently verified OEM parts");
}

foreach (['AAD349hHPC476', 'AAS112CLJ476', 'HPE54812.uncg.edu'] as $unresolvedModel) {
    $assert(
        resolveTonerPartNumbers('HP', $unresolvedModel)['matched'] === false,
        "$unresolvedModel must remain unmatched rather than receive a guessed toner"
    );
}

if ($failures) {
    fwrite(STDERR, "OEM toner catalog tests failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "OEM toner catalog tests passed.\n";
exit(0);

/*
CHANGELOG
2026-11-25 Codex
- Added exact alias, multiple-yield, brand isolation, and no-match coverage.
2026-11-30 Codex
- Added exact active-fleet coverage for every independently verified model.
- Added contamination, missing-SKU, complete-part-number, and malformed-model regression coverage.
*/
