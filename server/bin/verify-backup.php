<?php
declare(strict_types=1);

/**
 * FIXXAR GROUP — offline, read-only backup preflight.
 *
 * This utility never connects to MySQL, extracts files, changes the archive,
 * or imports SQL. It validates the ZIP contents against BACKUP-MANIFEST.json.
 * Run: php server/bin/verify-backup.php /path/to/FIXXAR-GROUP-BACKUP.zip
 * Test: php server/bin/verify-backup.php --self-test
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

function fxgBackupFail(string $message): never
{
    throw new RuntimeException($message);
}

/** Read and hash one ZIP entry without extracting it to disk. */
function fxgHashZipEntry(ZipArchive $zip, string $name): array
{
    $stream = $zip->getStream($name);
    if (!is_resource($stream)) {
        fxgBackupFail('Não foi possível ler uma entrada do ZIP: ' . $name);
    }

    $context = hash_init('sha256');
    $bytes = 0;
    $failed = false;

    while (!feof($stream)) {
        $chunk = fread($stream, 1048576);
        if ($chunk === false || ($chunk === '' && !feof($stream))) {
            $failed = true;
            break;
        }
        $chunkLength = strlen($chunk);
        if ($bytes > PHP_INT_MAX - $chunkLength) {
            $failed = true;
            break;
        }
        $bytes += $chunkLength;
        hash_update($context, $chunk);
    }

    $closed = fclose($stream);
    if ($failed || !$closed) {
        fxgBackupFail('Falha durante a leitura integral da entrada: ' . $name);
    }

    return ['bytes' => $bytes, 'sha256' => hash_final($context)];
}

/** Reject paths which could escape the archive namespace or contain secrets. */
function fxgValidateBackupPath(string $path): void
{
    if ($path === '' ||
        !str_starts_with($path, 'site/') ||
        str_contains($path, '\\') ||
        str_contains($path, "\0") ||
        preg_match('/[\x00-\x1F\x7F]/', $path) === 1 ||
        str_starts_with($path, '/') ||
        str_contains($path, '//')) {
        fxgBackupFail('O manifesto contém um caminho de arquivo inválido.');
    }

    $segments = explode('/', $path);
    foreach ($segments as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            fxgBackupFail('O manifesto contém um caminho inseguro.');
        }
        if (in_array(strtolower($segment), ['.git', 'node_modules', 'vendor'], true)) {
            fxgBackupFail('O pacote contém uma pasta que não deve ser restaurada.');
        }
    }

    $lower = strtolower($path);
    $blockedExact = [
        'site/server/config.php',
        'site/server/instalar-admin.php',
        'site/server/diagnostico.php',
        'site/server/teste-php.php',
        'site/server/acesso-inicial.php',
        'site/server/api/index_antigo.php',
        'site/server/storage/owner-setup.lock',
    ];
    if (in_array($lower, $blockedExact, true) ||
        preg_match('#(^|/)\.env(?:\..*)?$#i', $path) === 1 ||
        preg_match('#(^|/)[^/]*\.log$#i', $path) === 1 ||
        preg_match('#\.zip$#i', $path) === 1 ||
        preg_match('#^site/server/storage/(?:backups|tmp)(?:/|$)#i', $path) === 1) {
        fxgBackupFail('O pacote contém um arquivo reservado, temporário ou sensível.');
    }
}

/**
 * Validate a complete FIXXAR GROUP backup without extracting or importing it.
 *
 * @return array{tables:int, rows:int, site_files:int, media_bytes:int, database_bytes:int}
 */
function fxgValidateBackupArchive(string $archivePath): array
{
    if (!class_exists('ZipArchive')) {
        fxgBackupFail('A extensão PHP ZipArchive não está disponível.');
    }
    if (!is_file($archivePath) || !is_readable($archivePath)) {
        fxgBackupFail('O arquivo ZIP não existe ou não pode ser lido.');
    }

    $zip = new ZipArchive();
    $opened = $zip->open($archivePath, ZipArchive::CHECKCONS);
    if ($opened !== true) {
        fxgBackupFail('O ZIP não passou na verificação estrutural.');
    }

    try {
        if ($zip->numFiles < 3) {
            fxgBackupFail('O pacote está incompleto: faltam entradas obrigatórias.');
        }

        $archiveNames = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            if (!is_string($name) || $name === '' || isset($archiveNames[$name])) {
                fxgBackupFail('O ZIP contém nomes de entrada inválidos ou duplicados.');
            }
            $archiveNames[$name] = true;
        }

        foreach (['BACKUP-MANIFEST.json', 'RESTORE-README.txt', 'database/fixxar-group.sql'] as $required) {
            if (!isset($archiveNames[$required])) {
                fxgBackupFail('O pacote não contém uma entrada obrigatória: ' . $required);
            }
        }

        $readmeStat = $zip->statName('RESTORE-README.txt');
        if (!is_array($readmeStat) || (int)($readmeStat['size'] ?? 0) < 1) {
            fxgBackupFail('As instruções de restauração estão ausentes ou vazias.');
        }

        $manifestRaw = $zip->getFromName('BACKUP-MANIFEST.json');
        if (!is_string($manifestRaw) || strlen($manifestRaw) > 67108864) {
            fxgBackupFail('O manifesto está ausente, ilegível ou excede o limite de segurança.');
        }
        try {
            $manifest = json_decode($manifestRaw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            fxgBackupFail('O manifesto não contém JSON válido.');
        }

        if (!is_array($manifest) ||
            ($manifest['format'] ?? null) !== 'fixxar-group-complete-backup' ||
            ($manifest['schema_version'] ?? null) !== 1) {
            fxgBackupFail('Formato ou versão do manifesto não reconhecido.');
        }

        $database = $manifest['database'] ?? null;
        if (!is_array($database) ||
            ($database['dump'] ?? null) !== 'database/fixxar-group.sql' ||
            !is_int($database['bytes'] ?? null) || $database['bytes'] < 1 ||
            !is_int($database['tables'] ?? null) || $database['tables'] < 1 ||
            !is_int($database['rows'] ?? null) || $database['rows'] < 0 ||
            !is_string($database['sha256'] ?? null) ||
            preg_match('/^[a-f0-9]{64}$/', $database['sha256']) !== 1) {
            fxgBackupFail('Os metadados do banco de dados no manifesto são inválidos.');
        }

        $dumpStat = $zip->statName('database/fixxar-group.sql');
        if (!is_array($dumpStat) || (int)($dumpStat['size'] ?? -1) !== $database['bytes']) {
            fxgBackupFail('O tamanho do dump SQL não confere com o manifesto.');
        }
        $dumpDigest = fxgHashZipEntry($zip, 'database/fixxar-group.sql');
        if ($dumpDigest['bytes'] !== $database['bytes'] ||
            !hash_equals($database['sha256'], $dumpDigest['sha256'])) {
            fxgBackupFail('A integridade SHA-256 do dump SQL falhou.');
        }

        $files = $manifest['files'] ?? null;
        if (!is_array($files) || !array_is_list($files)) {
            fxgBackupFail('A lista de arquivos do manifesto está ausente ou inválida.');
        }
        if (!is_int($manifest['site_files'] ?? null) ||
            $manifest['site_files'] !== count($files) ||
            !is_int($manifest['media_bytes'] ?? null) ||
            $manifest['media_bytes'] < 0) {
            fxgBackupFail('Os totais de arquivos ou mídia não conferem com o manifesto.');
        }

        $expectedNames = [
            'BACKUP-MANIFEST.json' => true,
            'RESTORE-README.txt' => true,
            'database/fixxar-group.sql' => true,
        ];
        $mediaBytes = 0;

        foreach ($files as $file) {
            if (!is_array($file) ||
                !is_string($file['path'] ?? null) ||
                !is_int($file['bytes'] ?? null) || $file['bytes'] < 0 ||
                !is_string($file['sha256'] ?? null) ||
                preg_match('/^[a-f0-9]{64}$/', $file['sha256']) !== 1) {
                fxgBackupFail('O manifesto contém metadados de arquivo inválidos.');
            }

            $path = $file['path'];
            fxgValidateBackupPath($path);
            if (isset($expectedNames[$path])) {
                fxgBackupFail('O manifesto contém caminhos duplicados.');
            }
            $expectedNames[$path] = true;

            $stat = $zip->statName($path);
            if (!is_array($stat) || (int)($stat['size'] ?? -1) !== $file['bytes']) {
                fxgBackupFail('O tamanho de um arquivo do site não confere: ' . $path);
            }

            $digest = fxgHashZipEntry($zip, $path);
            if ($digest['bytes'] !== $file['bytes'] ||
                !hash_equals($file['sha256'], $digest['sha256'])) {
                fxgBackupFail('A integridade SHA-256 de um arquivo falhou: ' . $path);
            }

            if (str_starts_with($path, 'site/server/storage/media/')) {
                if ($mediaBytes > PHP_INT_MAX - $file['bytes']) {
                    fxgBackupFail('O total de mídia excede o limite numérico suportado.');
                }
                $mediaBytes += $file['bytes'];
            }
        }

        if ($mediaBytes !== $manifest['media_bytes']) {
            fxgBackupFail('O total de bytes da biblioteca de mídia não confere.');
        }

        foreach ($archiveNames as $name => $_present) {
            if (!isset($expectedNames[$name])) {
                fxgBackupFail('O ZIP contém uma entrada não declarada no manifesto: ' . $name);
            }
        }
        foreach ($expectedNames as $name => $_expected) {
            if (!isset($archiveNames[$name])) {
                fxgBackupFail('Uma entrada declarada no manifesto está ausente: ' . $name);
            }
        }

        if (!$zip->close()) {
            fxgBackupFail('Não foi possível finalizar a leitura do arquivo ZIP.');
        }

        return [
            'tables' => $database['tables'],
            'rows' => $database['rows'],
            'site_files' => count($files),
            'media_bytes' => $mediaBytes,
            'database_bytes' => $dumpDigest['bytes'],
        ];
    } catch (Throwable $error) {
        $zip->close();
        throw $error;
    }
}

/** Build controlled fixtures so CI can prove valid and tampered archives behave differently. */
function fxgCreateBackupFixture(
    string $path,
    string $sql,
    array $actualFiles,
    array $manifestFiles,
    array $extraEntries = []
): void {
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fxgBackupFail('Não foi possível criar o ZIP temporário do teste.');
    }

    $mediaBytes = 0;
    foreach ($manifestFiles as $file) {
        if (str_starts_with((string)$file['path'], 'site/server/storage/media/')) {
            $mediaBytes += (int)$file['bytes'];
        }
    }
    $manifest = [
        'format' => 'fixxar-group-complete-backup',
        'schema_version' => 1,
        'created_at' => gmdate('c'),
        'database' => [
            'tables' => 1,
            'rows' => 1,
            'dump' => 'database/fixxar-group.sql',
            'bytes' => strlen($sql),
            'sha256' => hash('sha256', $sql),
        ],
        'site_files' => count($manifestFiles),
        'media_bytes' => $mediaBytes,
        'files' => $manifestFiles,
    ];

    $zip->addFromString('database/fixxar-group.sql', $sql);
    foreach ($actualFiles as $file) {
        $zip->addFromString($file['path'], $file['content']);
    }
    foreach ($extraEntries as $name => $value) {
        $zip->addFromString($name, $value);
    }
    $zip->addFromString('RESTORE-README.txt', "Instruções de restauração de teste.\n");
    $zip->addFromString(
        'BACKUP-MANIFEST.json',
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
    );
    if (!$zip->close()) {
        fxgBackupFail('Não foi possível concluir o ZIP temporário do teste.');
    }
}

function fxgRunBackupVerifierSelfTest(): void
{
    if (!class_exists('ZipArchive')) {
        fxgBackupFail('O teste requer a extensão PHP ZipArchive.');
    }

    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fixxar-backup-verify-' . bin2hex(random_bytes(8));
    if (!mkdir($directory, 0700)) {
        fxgBackupFail('Não foi possível criar a pasta temporária do teste.');
    }

    try {
        $sql = "-- synthetic test only\nCREATE TABLE example (id INT);\nINSERT INTO example VALUES (1);\n";
        $siteContent = "<!doctype html><title>Fixture</title>\n";
        $mediaContent = "synthetic-media-fixture";
        $manifestFiles = [
            ['path' => 'site/index.html', 'bytes' => strlen($siteContent), 'sha256' => hash('sha256', $siteContent)],
            ['path' => 'site/server/storage/media/fixture.bin', 'bytes' => strlen($mediaContent), 'sha256' => hash('sha256', $mediaContent)],
        ];
        $actualFiles = [
            ['path' => 'site/index.html', 'content' => $siteContent],
            ['path' => 'site/server/storage/media/fixture.bin', 'content' => $mediaContent],
        ];

        $validPath = $directory . DIRECTORY_SEPARATOR . 'valid.zip';
        fxgCreateBackupFixture($validPath, $sql, $actualFiles, $manifestFiles);
        $summary = fxgValidateBackupArchive($validPath);
        if ($summary['tables'] !== 1 || $summary['site_files'] !== 2 ||
            $summary['media_bytes'] !== strlen($mediaContent) ||
            $summary['database_bytes'] !== strlen($sql)) {
            fxgBackupFail('O verificador não retornou o resumo esperado no teste positivo.');
        }

        $tamperedPath = $directory . DIRECTORY_SEPARATOR . 'tampered.zip';
        $tamperedFiles = $actualFiles;
        $tamperedFiles[0]['content'] = "<!doctype html><title>Alterado</title>\n";
        fxgCreateBackupFixture($tamperedPath, $sql, $tamperedFiles, $manifestFiles);
        $tamperingRejected = false;
        try {
            fxgValidateBackupArchive($tamperedPath);
        } catch (Throwable $expected) {
            $tamperingRejected = true;
        }
        if (!$tamperingRejected) {
            fxgBackupFail('O teste detectou que um arquivo adulterado não foi rejeitado.');
        }

        $extraPath = $directory . DIRECTORY_SEPARATOR . 'extra-entry.zip';
        fxgCreateBackupFixture($extraPath, $sql, $actualFiles, $manifestFiles, [
            'site/unlisted.txt' => 'not declared in manifest',
        ]);
        $extraRejected = false;
        try {
            fxgValidateBackupArchive($extraPath);
        } catch (Throwable $expected) {
            $extraRejected = true;
        }
        if (!$extraRejected) {
            fxgBackupFail('O teste detectou que uma entrada não declarada não foi rejeitada.');
        }

        $sensitivePath = $directory . DIRECTORY_SEPARATOR . 'sensitive-path.zip';
        $secretPlaceholder = '<?php // synthetic secret placeholder';
        $sensitiveFiles = $manifestFiles;
        $sensitiveFiles[] = [
            'path' => 'site/server/config.php',
            'bytes' => strlen($secretPlaceholder),
            'sha256' => hash('sha256', $secretPlaceholder),
        ];
        $sensitiveActualFiles = $actualFiles;
        $sensitiveActualFiles[] = [
            'path' => 'site/server/config.php',
            'content' => $secretPlaceholder,
        ];
        fxgCreateBackupFixture($sensitivePath, $sql, $sensitiveActualFiles, $sensitiveFiles);
        $sensitiveRejected = false;
        try {
            fxgValidateBackupArchive($sensitivePath);
        } catch (Throwable $expected) {
            $sensitiveRejected = true;
        }
        if (!$sensitiveRejected) {
            fxgBackupFail('O teste detectou que um caminho sensível declarado não foi rejeitado.');
        }

        echo "✓ Backup ZIP válido aprovado.\n";
        echo "✓ Arquivo adulterado rejeitado.\n";
        echo "✓ Entrada extra não declarada rejeitada.\n";
        echo "✓ Caminho sensível declarado no manifesto rejeitado.\n";
        echo "Autoteste do verificador concluído.\n";
    } finally {
        foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $item) {
            if (is_file($item)) {
                unlink($item);
            }
        }
        rmdir($directory);
    }
}

if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "Erro: ative a extensão PHP ZipArchive.\n");
    exit(2);
}

$args = array_slice($argv, 1);
try {
    if ($args === ['--self-test']) {
        fxgRunBackupVerifierSelfTest();
        exit(0);
    }
    if (count($args) !== 1 || $args[0] === '' || str_starts_with($args[0], '--')) {
        fwrite(STDERR, "Uso: php server/bin/verify-backup.php /caminho/backup.zip\n");
        fwrite(STDERR, "Teste: php server/bin/verify-backup.php --self-test\n");
        exit(2);
    }

    $summary = fxgValidateBackupArchive($args[0]);
    echo "BACKUP VÁLIDO — integridade estrutural e SHA-256 confirmados.\n";
    echo "Tabelas: {$summary['tables']} | Registros: {$summary['rows']}\n";
    echo "Arquivos: {$summary['site_files']} | Mídia: {$summary['media_bytes']} bytes\n";
    echo "Dump SQL: {$summary['database_bytes']} bytes\n";
    echo "Nenhum arquivo foi extraído e nenhum banco de dados foi alterado.\n";
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, "BACKUP REPROVADO — " . $error->getMessage() . "\n");
    exit(1);
}
