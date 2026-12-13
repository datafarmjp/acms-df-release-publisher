<?php
// Local fixtures only. A rejected webhook must never reach the CMS database.
use Acms\Plugins\DF_ReleasePublisher\Services\ReleaseFeed;
use Acms\Plugins\DF_ReleasePublisher\Services\ReleaseEntryPublisher;

require_once dirname(__DIR__) . '/Services/ReleaseFeed.php';
require_once dirname(__DIR__) . '/Services/ReleaseEntryPublisher.php';

$path = tempnam(sys_get_temp_dir(), 'dfrp-');
if ($path === false) throw new RuntimeException('Cannot create a local fixture.');
try {
    $products = [
        ['product' => 'A', 'display_name' => 'App A', 'json_url' => $path],
        ['product' => 'B', 'display_name' => 'App B', 'json_url' => $path],
    ];
    $a = ['product' => 'A', 'version' => '1.0'];
    $b = ['product' => 'B', 'version' => '1.0'];
    foreach ([$b, ['version' => '1.0'], ['product' => 'B', 'releases' => [$a]],
        ['product' => 'A', 'releases' => [$a, $b]], ['releases' => [$b]]] as $feed) {
        file_put_contents($path, json_encode($feed));
        $result = ReleaseEntryPublisher::publishLatest($products, 10, [], $a);
        if ($result['created'] || $result['existing'] || ($result['errors'][0]['product'] ?? '') !== 'A'
            || strpos($result['errors'][0]['message'], 'product') === false) {
            throw new RuntimeException('Mismatched or absent product accepted.');
        }
    }
    foreach ([$a, ['product' => 'A', 'releases' => [['version' => '1.0']]], ['releases' => [$a]]] as $feed) {
        file_put_contents($path, json_encode($feed));
        $result = ReleaseFeed::preview([$products[0]], 10);
        if ($result['errors'] || $result['amount'] !== 1 || $result['releases'][0]['product'] !== 'A') {
            throw new RuntimeException('Matching product rejected.');
        }
    }
    file_put_contents($path, json_encode(['product'=>'A', 'releases'=>[
        ['date'=>'2026-01-01', 'version'=>'1.0'],
        ['date'=>'2026-01-03', 'version'=>'1.2'],
        ['date'=>'2026-01-02', 'version'=>'1.1'],
    ]]));
    foreach ([0=>['1.2'], 2=>['1.2', '1.1'], 50=>['1.2', '1.1', '1.0']] as $limit=>$versions) {
        $preview = ReleaseFeed::preview($products, $limit);
        $rows = ReleaseFeed::rows($products, $limit);
        if (array_column($rows, 'version') !== $versions || $preview['releases'] !== $rows
            || count($preview['errors']) !== 1 || $preview['errors'][0]['product'] !== 'B') {
            throw new RuntimeException('Preview and published feed diverged.');
        }
    }
    $list = ['product'=>'A', 'releases'=>[
        ['date'=>'2026-01-03', 'version'=>'1.0.9'],
        ['date'=>'2026-01-03', 'version'=>'1.0.10'],
        ['date'=>'2026-01-01', 'version'=>'1.0.1'],
    ]];
    file_put_contents($path, json_encode($list));
    $one = [$products[0]];
    if (array_column(ReleaseFeed::rows($one, 1), 'version') !== ['1.0.10']) {
        throw new RuntimeException('Same-day releases must prefer the newer version.');
    }
    foreach (['1.0.10', '1.0.9', '1.0.1'] as $version) {
        $preview = ReleaseFeed::preview($one, 1, $version);
        if ($preview['errors'] || array_column($preview['releases'], 'version') !== [$version]) {
            throw new RuntimeException('Version must be selected before limiting rows.');
        }
    }
    $missing = ReleaseEntryPublisher::publishLatest($one, 10, [], $a);
    if ($missing['created'] || $missing['existing'] || count($missing['errors']) !== 1
        || !str_contains($missing['errors'][0]['message'], 'version')) {
        throw new RuntimeException('A missing version must report one mismatch per product.');
    }
    $list['releases'][] = $b;
    file_put_contents($path, json_encode($list));
    $invalid = ReleaseFeed::preview($one, 1, '1.0.10');
    if ($invalid['releases'] || !str_contains($invalid['errors'][0]['message'] ?? '', 'product')) {
        throw new RuntimeException('Filtering must not hide a foreign product.');
    }
    echo "PASS same-day ordering and version selection before limit\n";
    foreach ([['version'=>['1.0']], ['version'=>true], ['version'=>str_repeat('2', 41)],
        ['version'=>'1.0', 'date'=>'2026-02-29'], ['version'=>'1.0', 'date'=>['2026-01-01']]] as $bad) {
        file_put_contents($path, json_encode(['product'=>'A'] + $bad));
        $invalid = ReleaseFeed::preview($one, 1);
        if ($invalid['releases'] || !$invalid['errors']) {
            throw new RuntimeException('Invalid release identity or date accepted.');
        }
    }
    file_put_contents($path, json_encode($a + ['date'=>'2024-02-29']));
    if ((ReleaseFeed::rows($one, 1)[0]['date'] ?? '') !== '2024-02-29') {
        throw new RuntimeException('Valid leap date rejected.');
    }
    echo "PASS release identifiers and calendar dates\n";
    $long = str_repeat('1', 39);
    foreach (['1', '2'] as $suffix) {
        file_put_contents($path, json_encode(['version'=>$long.$suffix] + $a));
        if ((ReleaseFeed::rows($one, 1)[0]['tag'] ?? '') !== 'v'.$long.$suffix) {
            throw new RuntimeException('Default release tag lost the last character.');
        }
    }
    file_put_contents($path, json_encode($a + ['tag'=>'v0.9']));
    if (ReleaseFeed::rows($one, 1)) throw new RuntimeException('Contradictory version tag accepted.');
    file_put_contents($path, json_encode($a + ['tag'=>'release-stable']));
    if ((ReleaseFeed::rows($one, 1)[0]['tag'] ?? '') !== 'release-stable') {
        throw new RuntimeException('Custom release tag lost.');
    }
    echo "PASS release tag length and version binding\n";
    if (ReleaseFeed::rows([], 10) !== []) throw new RuntimeException('Empty feed returned releases.');
    echo "PASS feed ordering, limit, partial errors and empty product list\n";
    echo "PASS release product binding (8 cases)\n";
} finally {
    unlink($path);
}
