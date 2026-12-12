<?php

/** Standalone registration regression. No CMS boot, database, or filesystem writes. */
namespace Acms\Services\Common {
    class InjectTemplate
    {
        public array $templates = [];
        private static ?self $instance = null;

        public static function singleton(): self
        {
            return self::$instance ??= new self();
        }

        public function add(string $type, string $path): void
        {
            $this->templates[$type][] = $path;
        }
    }
}

namespace {
    use Acms\Plugins\DF_ReleasePublisher\ServiceProvider;
    use Acms\Services\Common\InjectTemplate;

    class ACMS_App {}

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    if (($argv[1] ?? '') !== '--case') {
        foreach (['undefined', 'public', 'top', 'entry_index', 'entry_editor', 'app_other', 'app_df-release-publisher'] as $page) {
            $command = array_map('escapeshellarg', [PHP_BINARY, __FILE__, '--case', $page]);
            passthru(implode(' ', $command), $status);
            check($status === 0, "Admin template scope failed: {$page}");
        }
        echo "PASS 7 admin template scope cases\n";
        exit(0);
    }

    $page = $argv[2];
    if ($page !== 'undefined') {
        define('ADMIN', $page === 'public' ? false : $page);
    }
    define('PLUGIN_DIR', '/extension/plugins/');

    require dirname(__DIR__) . '/ServiceProvider.php';
    $method = new \ReflectionMethod(ServiceProvider::class, 'injectAdminTemplate');
    $method->invoke(new ServiceProvider());

    $expected = $page === 'app_df-release-publisher' ? [
        'admin-main' => [PLUGIN_DIR . 'DF_ReleasePublisher/template/admin/app/df-release-publisher.html'],
        'admin-topicpath' => [PLUGIN_DIR . 'DF_ReleasePublisher/template/admin/topicpath/df-release-publisher.html'],
    ] : [];
    check(InjectTemplate::singleton()->templates === $expected,
        "{$page}: settings and topicpath are registered only on the DFリリース page");
    echo "PASS admin template scope {$page}\n";
}
