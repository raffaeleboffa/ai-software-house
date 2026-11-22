<?php
declare(strict_types=1);

// Uso: php scripts/lint.php  -> esegue `php -l` su tutti i file PHP del progetto.
$root = dirname(__DIR__);
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$failed = 0;
$count = 0;
foreach ($it as $f) {
    $p = $f->getPathname();
    if (!str_ends_with($p, '.php') || str_contains($p, '/vendor/') || str_contains($p, '/workspace/')) {
        continue;
    }
    $count++;
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($p) . ' 2>&1', $out, $rc);
    if ($rc !== 0) {
        $failed++;
        echo implode("\n", $out) . "\n";
    }
}
echo "{$count} file controllati, {$failed} con errori.\n";
exit($failed === 0 ? 0 : 1);
