<?php
declare(strict_types=1);

namespace TerraBela\Ops;

use TerraBela\Core\Db;

/**
 * Aplica as migrations de database/migrations em ordem (linha de comando, instalador e automático).
 *
 * - Trava no MySQL (GET_LOCK) para dois processos nunca migrarem ao mesmo tempo.
 * - Com o banco já em uso, faz backup antes (BackupService) — se o backup falhar, não migra.
 * - Retomada segura: se uma migration ficou pela metade (ex.: importação interrompida no phpMyAdmin),
 *   comandos que só repetem o que já existe (tabela/coluna/índice/linha já criados) são pulados e
 *   registrados; qualquer outro erro para tudo e é informado.
 */
final class Migrator
{
    private const LOCK = 'tbf_schema_migrate';
    /** Erros MySQL/MariaDB que significam "isto já foi feito". */
    private const ALREADY_DONE = [
        1050 => 'tabela já existe',
        1060 => 'coluna já existe',
        1061 => 'índice já existe',
        1062 => 'linha já existe',
        1022 => 'chave já existe',
        1826 => 'chave estrangeira já existe',
        1091 => 'item a remover já não existe',
    ];

    public function __construct(private Db $db, private string $dir, private ?BackupService $backups = null)
    {
    }

    /** @return list<string> versões em database/migrations, em ordem */
    public function available(): array
    {
        $files = glob($this->dir . '/*.sql') ?: [];
        sort($files);
        return array_map(static fn (string $f) => basename($f, '.sql'), $files);
    }

    /** @return array<string,string> versão => applied_at */
    public function applied(): array
    {
        $has = $this->db->one("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'");
        if ((int) $has['n'] === 0) {
            return [];
        }
        $out = [];
        foreach ($this->db->all('SELECT * FROM schema_migrations ORDER BY version') as $r) {
            $out[(string) $r['version']] = (string) ($r['applied_at'] ?? '');
        }
        return $out;
    }

    /** @return list<string> */
    public function pending(): array
    {
        $applied = $this->applied();
        return array_values(array_filter($this->available(), static fn (string $v) => !isset($applied[$v])));
    }

    /**
     * Aplica o que falta. Retorna o relatório; lança exceção se algo der errado (nada é escondido).
     * @return array{applied:list<string>,skipped:list<string>,backup:?string,locked:bool}
     */
    public function run(bool $backup = true, int $lockWait = 0): array
    {
        $report = ['applied' => [], 'skipped' => [], 'backup' => null, 'locked' => false];
        $got = (int) ($this->db->one('SELECT GET_LOCK(?, ?) AS l', [self::LOCK, $lockWait])['l'] ?? 0);
        if ($got !== 1) {
            $report['locked'] = true;
            return $report;
        }
        try {
            $pending = $this->pending();
            if ($pending === []) {
                return $report;
            }
            if ($backup && $this->backups !== null && $this->applied() !== []) {
                $report['backup'] = $this->backups->create()['file'];
            }
            foreach ($pending as $version) {
                $sql = (string) file_get_contents($this->dir . '/' . $version . '.sql');
                foreach (self::split($sql) as $i => $statement) {
                    try {
                        $this->db->pdo->exec($statement);
                    } catch (\PDOException $e) {
                        $code = (int) ($e->errorInfo[1] ?? 0);
                        if (!isset(self::ALREADY_DONE[$code])) {
                            throw new \RuntimeException("Migration $version, comando " . ($i + 1) . ': ' . $e->getMessage(), 0, $e);
                        }
                        $report['skipped'][] = "$version #" . ($i + 1) . ' (' . self::ALREADY_DONE[$code] . ')';
                    }
                }
                // Garante o registro mesmo se o INSERT do arquivo foi pulado.
                $this->db->exec('INSERT IGNORE INTO schema_migrations (version) VALUES (?)', [$version]);
                try {
                    $this->db->exec('UPDATE schema_migrations SET checksum = ? WHERE version = ?', [hash('sha256', $sql), $version]);
                } catch (\PDOException) {
                    // Coluna checksum só existe a partir da 001 completa; sem ela segue sem o hash.
                }
                $report['applied'][] = $version;
            }
            return $report;
        } finally {
            $this->db->one('SELECT RELEASE_LOCK(?) AS r', [self::LOCK]);
        }
    }

    /** Divide o SQL em comandos por ';' no fim da linha, ignorando comentários de linha. @return list<string> */
    public static function split(string $sql): array
    {
        $out = [];
        $buf = '';
        foreach (preg_split('/\R/', $sql) ?: [] as $line) {
            $trim = trim($line);
            if ($buf === '' && ($trim === '' || str_starts_with($trim, '--'))) {
                continue;
            }
            $buf .= $line . "\n";
            if (str_ends_with($trim, ';')) {
                $out[] = trim($buf);
                $buf = '';
            }
        }
        if (trim($buf) !== '') {
            $out[] = trim($buf);
        }
        return $out;
    }
}
