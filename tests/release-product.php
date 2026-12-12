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
    if (ReleaseFeed::rows([], 10) !== []) throw new RuntimeException('Empty feed returned releases.');
    echo "PASS feed ordering, limit, partial errors and empty product list\n";
    echo "PASS release product binding (8 cases)\n";
} finally {
    unlink($path);
}
