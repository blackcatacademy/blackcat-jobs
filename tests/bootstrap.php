<?php
declare(strict_types=1);

$autoloadCandidates = [
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/../../blackcat-core/vendor/autoload.php',
    __DIR__ . '/../../blackcat-database/vendor/autoload.php',
];

$autoloadFound = false;
foreach ($autoloadCandidates as $candidate) {
    if (is_file($candidate)) {
        require $candidate;
        $autoloadFound = true;
        break;
    }
}

if (!$autoloadFound) {
    throw new RuntimeException('Cannot find an autoloader; run composer install or use the monorepo vendor.');
}

function bcjobs_register_psr4(string $prefix, string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    spl_autoload_register(static function (string $class) use ($prefix, $dir): void {
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }

        $relative = substr($class, strlen($prefix));
        $path = $dir . '/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }, true, true);
}

bcjobs_register_psr4('BlackCat\\Jobs\\', __DIR__ . '/../src');
bcjobs_register_psr4('BlackCat\\Database\\', __DIR__ . '/../../blackcat-database/src');
bcjobs_register_psr4('BlackCat\\Database\\Packages\\SystemJobs\\', __DIR__ . '/../../blackcat-database/packages/system-jobs/src');
bcjobs_register_psr4('BlackCat\\Core\\', __DIR__ . '/../../blackcat-core/src');
