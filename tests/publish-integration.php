<?php
require dirname(__DIR__, 2) . '/_shared/tests/support/isolated-cms.php';

use Acms\Plugins\DF_ReleasePublisher\Services\ReleaseEntryPublisher;

$engine = DB::getInstance();
$probe = new class($engine) {
    public string $failure = '';
    public string $throwTable = '';
    public function __construct(private object $engine) {}
    public function __call($method, $args) { return $this->engine->$method(...$args); }
    public function query($sql, $mode = 'row', ...$args) {
        $text = is_array($sql) ? $sql['sql'] : (string)$sql;
        if ($this->throwTable !== '' && preg_match('/INSERT INTO `?acms_' . $this->throwTable . '`?\\s*\\(/i', $text)) {
            throw new RuntimeException('fixture write exception');
        }
        $result = $this->engine->query($sql, $mode, ...$args);
        if ($result === false && $mode !== 'one' && $mode !== 'row') {
            $this->failure = json_encode($sql);
        }
        return $result;
    }
};
DB::swap($probe);

if ($ownsDatabase) {
    $testPdo->exec("INSERT INTO acms_blog (blog_id, blog_parent, blog_left, blog_right, blog_status, blog_name, blog_domain) VALUES (1,0,1,2,'open','Fixture','localhost')");
    $testPdo->exec("INSERT INTO acms_category (category_id, category_blog_id, category_code, category_status) VALUES (1,1,'fixture','open')");
    $testPdo->exec("INSERT INTO acms_user (user_id, user_blog_id, user_auth, user_status) VALUES (1,1,'administrator','open')");
    $testPdo->exec('INSERT INTO acms_sequence () VALUES ()');
}
function publishFixture(string $version): array
{
    file_put_contents('release-fixture.json', json_encode(['product'=>'DF_Fixture', 'version'=>$version, 'tag'=>'v'.$version, 'changes'=>['Fixture change']]));
    return ReleaseEntryPublisher::publishLatest([
        ['product'=>'DF_Fixture', 'display_name'=>'Fixture', 'json_url'=>'release-fixture.json', 'entry_tags'=>['fixture']],
    ], 10, ['blog_id'=>1, 'category_id'=>1, 'user_id'=>1, 'status'=>'draft']);
}
if (!$ownsDatabase) {
    if (!empty($argv[2])) { file_put_contents($argv[2], 'ready'); }
    echo json_encode(publishFixture($argv[1] ?? '1.0.0')), "\n";
    exit(0);
}
$result = publishFixture('1.0.0');
testCheck(count($result['created']) === 1 && !$result['errors'], 'release is created: ' . json_encode($result) . $probe->failure);
$entryId = $result['created'][0]['eid'];
foreach (['entry'=>'entry_id', 'column'=>'column_entry_id', 'tag'=>'tag_entry_id', 'fulltext'=>'fulltext_eid'] as $table=>$column) {
    testCheck((int)$testPdo->query("SELECT COUNT(*) FROM acms_{$table} WHERE {$column}={$entryId}")->fetchColumn() === 1, $table . ' saved');
}
testCheck((int)$testPdo->query("SELECT COUNT(*) FROM acms_field WHERE field_eid={$entryId}")->fetchColumn() === 3, 'all nonempty release identity fields saved');
$result = publishFixture('1.0.0');
testCheck(count($result['existing']) === 1 && !$result['created'] && !$result['errors'], 'resend returns existing');

function counts(PDO $pdo): array
{
    $counts = [];
    foreach (['entry','column','tag','field','fulltext'] as $table) {
        $counts[$table] = (int)$pdo->query("SELECT COUNT(*) FROM acms_{$table}")->fetchColumn();
    }
    return $counts;
}
function fixtureLock(string $version): string
{
    return (new ReflectionMethod(ReleaseEntryPublisher::class, 'lockName'))->invoke(null, 1, 'DF_Fixture', $version);
}
// Real database triggers force failed writes even when CMS query() returns false.
foreach (['entry','column','tag','field','fulltext'] as $table) {
    $before = counts($testPdo);
    $testPdo->exec("CREATE TRIGGER fixture_failure BEFORE INSERT ON acms_{$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'");
    try {
        $result = publishFixture('fail-' . $table);
        testCheck(!$result['created'] && count($result['errors']) === 1, 'failed ' . $table . ' write is reported');
        testCheck(counts($testPdo) === $before, 'failed ' . $table . ' write rolls back all rows');
        $lock = fixtureLock('fail-' . $table);
        $q = $testPdo->prepare('SELECT GET_LOCK(?, 0)');
        $q->execute([$lock]);
        testCheck((int)$q->fetchColumn() === 1, 'failure releases advisory lock: ' . $table);
        $testPdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    } finally {
        $testPdo->exec('DROP TRIGGER fixture_failure');
    }
}

foreach (['entry','column','tag','field','fulltext'] as $table) {
    $before = counts($testPdo);
    $probe->throwTable = $table;
    try {
        $result = publishFixture('exception-' . $table);
        testCheck(!$result['created'] && count($result['errors']) === 1, 'exception at ' . $table . ' is reported');
        testCheck(counts($testPdo) === $before, 'exception at ' . $table . ' rolls back all rows');
        $lock = fixtureLock('exception-' . $table);
        $q = $testPdo->prepare('SELECT GET_LOCK(?, 0)');
        $q->execute([$lock]);
        testCheck((int)$q->fetchColumn() === 1, 'exception releases advisory lock: ' . $table);
        $testPdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    } finally {
        $probe->throwTable = '';
    }
}

function startWorker(string $version): array
{
    global $testDatabase, $testRoot;
    $ready = $testRoot . '/ready-' . bin2hex(random_bytes(4));
    $process = proc_open([PHP_BINARY, __FILE__, $version, $ready], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, null,
        array_merge(getenv(), ['DF_PLUGIN_TEST_DATABASE'=>$testDatabase]));
    if (!is_resource($process)) { throw new RuntimeException('Cannot start worker'); }
    fclose($pipes[0]);
    return [$process, $pipes, $ready];
}
function finishWorker(array $worker): array
{
    [$process, $pipes] = $worker;
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($process);
    $result = json_decode(trim($output), true);
    if ($code !== 0 || !is_array($result)) { throw new RuntimeException("Worker failed: {$error} {$output}"); }
    return $result;
}
$lock = fixtureLock('2.0.0');
$testPdo->prepare('SELECT GET_LOCK(?, 0)')->execute([$lock]);
$workers = [startWorker('2.0.0'), startWorker('2.0.0')];
$deadline = microtime(true) + 10;
while ((!is_file($workers[0][2]) || !is_file($workers[1][2])) && microtime(true) < $deadline) { usleep(10000); }
$testPdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
testCheck(is_file($workers[0][2]) && is_file($workers[1][2]), 'both concurrent callers reached publication');
$before = counts($testPdo);
$results = array_map('finishWorker', $workers);
testCheck(count($results[0]['created']) + count($results[1]['created']) === 1
    && count($results[0]['existing']) + count($results[1]['existing']) === 1
    && !$results[0]['errors'] && !$results[1]['errors'], 'concurrent duplicate creates once and returns existing once');
$after = counts($testPdo);
testCheck($after['entry'] === 2 && $after['column'] === 2 && $after['tag'] === 2 && $after['fulltext'] === 2 && $after['field'] === 6, 'concurrent callers create exactly one related data set');

// A held lock for one version must not block a different version.
$lock = fixtureLock('3.0.0');
$testPdo->prepare('SELECT GET_LOCK(?, 0)')->execute([$lock]);
try {
    $waiting = startWorker('3.0.0');
    $independent = finishWorker(startWorker('4.0.0'));
    testCheck(count($independent['created']) === 1 && !$independent['errors'], 'different version proceeds while another lock is held');
    $result = finishWorker($waiting);
    testCheck(!$result['created'] && count($result['errors']) === 1 && str_contains($result['errors'][0]['message'], 'ロック'), 'lock timeout returns retryable error without creating');
} finally {
    $testPdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
}
$result = publishFixture('3.0.0');
testCheck(count($result['created']) === 1 && !$result['errors'], 'timed-out request can be retried successfully');

testCheck((bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $testPdo->query('SELECT column_id FROM acms_column LIMIT 1')->fetchColumn()), 'current CMS body uses UUID v4');
// Exercise the legacy numeric-ID branch against a temporary schema, not production.
$testPdo->exec('RENAME TABLE acms_column TO acms_column_uuid_fixture');
$testPdo->exec('CREATE TABLE acms_column LIKE acms_column_uuid_fixture');
$testPdo->exec('ALTER TABLE acms_column MODIFY column_id INT NOT NULL');
$testPdo->exec('ALTER TABLE acms_sequence ADD COLUMN sequence_column_id INT NOT NULL DEFAULT 0');
foreach (['legacy-1','legacy-2'] as $version) {
    $result = publishFixture($version);
    testCheck(count($result['created']) === 1 && !$result['errors'], 'legacy numeric-ID publication succeeds: ' . $version);
}
testCheck(array_map('intval', $testPdo->query('SELECT column_id FROM acms_column ORDER BY column_id')->fetchAll(PDO::FETCH_COLUMN)) === [1,2], 'legacy IDs increment independently');
