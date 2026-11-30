import { readFileSync } from "node:fs";

const pkg = JSON.parse(readFileSync("package.json", "utf8"));
const app = readFileSync("src/App.tsx", "utf8");
const data = readFileSync("src/data.ts", "utf8");
const admin = readFileSync("src/Admin.tsx", "utf8");
const adminApi = readFileSync("src/adminApi.ts", "utf8");
const api = readFileSync("server/api/index.php", "utf8");
const backupVerifier = readFileSync("server/bin/verify-backup.php", "utf8");

const bootstrapChecks = [
  ["estado de carregamento explícito do bootstrap", /bootstrapState,setBootstrapState/.test(admin)],
  ["falha do bootstrap não injeta dados fictícios", /setBootstrapState\("error"\)/.test(admin) && admin.includes("Os dados não foram substituídos por exemplos.")],
  ["interface apresenta erro e opção de nova tentativa", admin.includes("Não foi possível carregar os dados oficiais.") && admin.includes("Tentar novamente")],
  ["nova tentativa usa a mesma rotina de carregamento", /onClick=\{\(\)=>void refreshAdminData\(\)\}/.test(admin)]
];
for (const [label, ok] of bootstrapChecks) {
  console.log(`${ok ? "✓" : "✗"} ${label}`);
  if (!ok) process.exitCode = 1;
}

const demoIsolationChecks = [
  ["universos demo não aparecem antes do bootstrap em sessão real", /useState<Universe\[]>\(\(\)=>live\?\[\]:readSaved\("fixxar-admin-universes",universes\)\)/.test(admin)],
  ["mensagens locais não contaminam a sessão real", /useState<Message\[]>\(\(\)=>live\?\[\]:readSaved\("fixxar-admin-messages",initialMessages\)\)/.test(admin)],
  ["rascunho local da página inicial não é carregado no ambiente real", /useState\(\(\)=>readHomeDraft\(!live\)\)/.test(admin) && /const saved=useLocal\?readSaved/.test(admin)],
  ["configurações locais não são reaproveitadas no ambiente real", /useState\(\(\)=>live\?\{siteName:/.test(admin)]
];
for (const [label, ok] of demoIsolationChecks) {
  console.log(`${ok ? "✓" : "✗"} ${label}`);
  if (!ok) process.exitCode = 1;
}

const universeSource = data.match(/export const universes:\s*Universe\[\]\s*=\s*\[([\s\S]*?)\];/)?.[1] ?? "";
const universeEntries = [...universeSource.matchAll(/\{([^{}]*)\}/g)].map((match) => match[1]);
const universeIds = universeEntries.map((entry) => entry.match(/\bid:\s*"([^"]+)"/)?.[1]).filter(Boolean);
const activeEntries = universeEntries.filter((entry) => /\bstatus:\s*"active"/.test(entry));
const developmentEntries = universeEntries.filter((entry) => /\bstatus:\s*"in-development"/.test(entry));

const textExportChecks = [
  ["slug institucional remove diacríticos após normalização Unicode", admin.includes('title.normalize("NFD").replace(/[\\u0300-\\u036f]/g,"")')],
  ["exportação CSV usa BOM Unicode real", admin.includes('const csv="\\uFEFF"')],
  ["exportação CSV usa quebras de linha reais", admin.includes('.join("\\r\\n")')]
];
const uploadAltSource = readFileSync("src/adminApi.ts", "utf8");
const uploadAltCheck = [
  ["nome alternativo de imagem remove extensão corretamente", uploadAltSource.includes('file.name.replace(/\\.[^.]+$/')]
];
for (const [label, ok] of [...textExportChecks, ...uploadAltCheck]) {
  console.log(`${ok ? "✓" : "✗"} ${label}`);
  if (!ok) process.exitCode = 1;
}

const requirements = [
  ["nome do projeto", pkg.name === "fixxar-group-portal"],
  ["React", Boolean(pkg.dependencies?.react)],
  ["Vite", Boolean(pkg.devDependencies?.vite)],
  ["grupo institucional", app.includes("FIXXAR GROUP")],
  ["universos de marca", universeEntries.length > 0],
  ["pilares", data.includes("export const pillars")],
  ["sete universos cadastrados incluindo YAD e ST SEG", universeIds.length === 7 && universeEntries.length === 7 && universeIds.includes("yad-sistemas-integrados") && universeIds.includes("st-seg")],
  ["identificadores únicos", universeIds.length === new Set(universeIds).size],
  ["links ativos em HTTPS", activeEntries.length === 2 && activeEntries.every((entry) => /\burl:\s*"https:\/\//.test(entry))],
  ["backup inclui páginas institucionais", admin.includes("institutionalPages,")],
  ["backup inclui índice de mídia", admin.includes("mediaIndex:mediaAssets.map")],
  ["backup completo é acionado somente para owner no painel", admin.includes('user?.role!=="owner"') && admin.includes('live?"Backup completo (.ZIP)"')],
  ["cliente baixa ZIP autenticado com CSRF", adminApi.includes("downloadCompleteBackup") && adminApi.includes('X-CSRF-Token') && adminApi.includes('response.blob()')],
  ["API protege backup com owner e CSRF", api.includes("if ($path === '/admin/backup' && $method === 'POST')") && api.includes("requireRole($admin, ['owner']);") && api.includes("requireCsrf();")],
  ["backup inclui dump SQL e tabelas", api.includes("SHOW FULL TABLES") && api.includes("SHOW CREATE TABLE") && api.includes("database/fixxar-group.sql")],
  ["backup exige que todas as tabelas usem InnoDB", api.includes("information_schema.TABLES") && api.includes("TABLE_TYPE = 'BASE TABLE'") && api.includes("$engineName !== 'INNODB'") && api.includes("Consistent backup requires InnoDB tables")],
  ["validação InnoDB ocorre antes do snapshot transacional", api.indexOf("information_schema.TABLES") < api.indexOf("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ") && api.indexOf("$unsupportedEngines") < api.indexOf("$pdo->beginTransaction();")],
  ["backup inclui arquivos do site e mídia", api.includes("RecursiveDirectoryIterator") && api.includes("server/storage/media/")],
  ["backup exclui configuração e instalador", api.includes("server/config.php") && api.includes("server/instalar-admin.php") && api.includes("BACKUP-MANIFEST.json")],
  ["dump SQL detecta gravações incompletas", api.includes("function writeAll") && api.includes("writeAll($sql,") && !api.includes("fwrite($sql,")],
  ["manifesto registra tamanho e SHA-256 do SQL", api.includes("'bytes' => $dumpBytes") && api.includes("'sha256' => $dumpSha256")],
  ["ZIP reabre com verificação de consistência", api.includes("ZipArchive::CHECKCONS")],
  ["SQL dentro do ZIP é lido e conferido por SHA-256", api.includes("hashZipEntry($verification, 'database/fixxar-group.sql')") && api.includes("hash_equals($dumpSha256, $verifiedDump['sha256'])")],
  ["manifesto registra hashes individuais de arquivos e mídia", api.includes("'files' => $fileEntries") && api.includes("hash_file('sha256', $absolute)")],
  ["cada arquivo do portal e mídia é relido do ZIP e conferido", api.includes("foreach ($fileEntries as $index => $expectedFile)") && api.includes("hashZipEntry($verification, $expectedFile['path'])") && api.includes("hash_equals($expectedFile['sha256'], $verifiedFile['sha256'])")],
  ["função de hash lê entradas ZIP em blocos", api.includes("function hashZipEntry") && api.includes("fread($stream, 1048576)")],
  ["verificador de backup é restrito a PHP CLI", backupVerifier.includes("PHP_SAPI !== 'cli'")],
  ["verificador abre ZIP com CHECKCONS e valida o manifesto", backupVerifier.includes("ZipArchive::CHECKCONS") && backupVerifier.includes("BACKUP-MANIFEST.json")],
  ["verificador confere SHA-256 de SQL e arquivos", backupVerifier.includes("database/fixxar-group.sql") && backupVerifier.includes("hash_equals($file['sha256'], $digest['sha256'])")],
  ["verificador rejeita caminhos sensíveis e entradas não declaradas", backupVerifier.includes("fxgValidateBackupPath") && backupVerifier.includes("entrada não declarada")],
  ["verificador não conecta ao banco nem extrai arquivos", !backupVerifier.includes("new PDO") && !backupVerifier.includes("mysqli") && !backupVerifier.includes("extractTo")],
  ["autoteste cobre ZIP válido, adulteração, entrada extra e caminho sensível declarado", backupVerifier.includes("fxgRunBackupVerifierSelfTest") && backupVerifier.includes("tamperingRejected") && backupVerifier.includes("extraRejected") && backupVerifier.includes("sensitiveRejected")],
  ["universos em desenvolvimento sem URL publicada", developmentEntries.length === 5 && developmentEntries.every((entry) => !/\burl:/.test(entry))]
];

let failed = false;
for (const [label, ok] of requirements) {
  console.log(`${ok ? "✓" : "✗"} ${label}`);
  if (!ok) failed = true;
}
if (failed) process.exit(1);
console.log("Verificação estrutural concluída.");
