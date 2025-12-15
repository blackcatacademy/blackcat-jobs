# BlackCat Jobs

`blackcat-jobs` je samostatný modul pro DB-backed job queue nad `blackcat-database` package `system-jobs`.

- Žádné raw PDO v aplikační logice: čtení/zápis přes generated repositories.
- Claim/lock používá `lockById(..., 'skip_locked')` pattern.

## Instalace

```bash
composer require blackcatacademy/blackcat-jobs
```

## Použití

```php
use BlackCat\Core\Database;
use BlackCat\Jobs\SystemJobsQueue;

$queue = new SystemJobsQueue(Database::getInstance());
$id = $queue->enqueue('email:send', ['notification_id' => 123], delaySeconds: 10);
$job = $queue->claimNext();
```

## Legacy kompatibilita

Starý `JobQueue` z `blackcat-core/src/JobQueue.php` je nyní shim a po instalaci tohoto modulu bude delegovat na `BlackCat\\Jobs\\CoreCompat\\JobQueue`.

