<?php
declare(strict_types=1);

namespace CertMock;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

/** SQLite への薄いラッパー。初回アクセス時にデータベースを作成する。 */
final class Db
{
    private const SCHEMA_VERSION = 1;

    public string $file;
    private PDO $pdo;

    private function __construct(string $file)
    {
        $this->file = $file;
        $this->pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 15, // 他のリクエストの書き込みを待つ秒数
            PDO::ATTR_STRINGIFY_FETCHES => true, // PHP のバージョンによる型の違いをなくす（all() を参照）
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA synchronous = NORMAL');
    }

    public static function open(): self
    {
        $dir = self::dataDir();
        $file = "$dir/mock.sqlite"; // 以前の版で作ったデータベースがあれば、そのまま使う
        if (!is_file($file)) {
            // .htaccess が効かない設定の Apache でも、.ht で始まるファイルは初期設定で公開されない
            $file = "$dir/.ht.mock.sqlite";
        }
        if (is_file($file) && !(is_readable($file) && is_writable($file))) {
            // 例えば php -S で作成したデータを、別のユーザーで動く Apache から使おうとした場合
            throw new RuntimeException("$file を読み書きできません。ファイルの所有者と PHP の実行ユーザーを合わせてください。");
        }
        $db = new self($file);
        if ((int) $db->value('PRAGMA user_version') < self::SCHEMA_VERSION) {
            $db->transaction(function () use ($db): void {
                // 同時アクセスで先に作成されていないか、ロックを取ってから確かめ直す
                if ((int) $db->value('PRAGMA user_version') < self::SCHEMA_VERSION) {
                    $db->pdo->exec((string) file_get_contents(__DIR__ . '/schema.sql'));
                    $db->pdo->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
                }
            });
            @chmod($db->file, 0600);
        }
        return $db;
    }

    /**
     * 保存先。環境変数 MOCK_DATA_DIR > data/ > 一時ディレクトリの順に使う。
     */
    public static function dataDir(): string
    {
        $configured = (string) (getenv('MOCK_DATA_DIR') ?: ($_SERVER['MOCK_DATA_DIR'] ?? ''));
        if ($configured !== '') {
            if (!is_dir($configured)) {
                @mkdir($configured, 0700, true);
            }
            if (!is_dir($configured) || !is_writable($configured)) {
                throw new RuntimeException("MOCK_DATA_DIR に書き込めません: $configured");
            }
            return rtrim($configured, '/\\');
        }
        $default = CERTMOCK_DIR . '/data';
        if (!is_file("$default/.htaccess")) {
            self::prepare($default);
        }
        if (is_dir($default) && is_writable($default)) {
            return $default;
        }
        $fallback = self::fallbackDir();
        if (!is_dir($fallback)) {
            @mkdir($fallback, 0700);
        }
        clearstatcache();
        $ownedByOther = function_exists('posix_geteuid') && @fileowner($fallback) !== posix_geteuid();
        if (is_link($fallback) || $ownedByOther || !is_dir($fallback) || !is_writable($fallback)) {
            throw new RuntimeException("データを保存できません。Web サーバーの実行ユーザーが書き込める $default を用意してください。");
        }
        return $fallback;
    }

    /** data/ がなければ作る。公開ディレクトリの中にあるので、Web サーバーから中身を取得されないようにしておく。 */
    private static function prepare(string $dir): void
    {
        @mkdir($dir, 0700);
        if (@scandir($dir) === ['.', '..']) { // 利用者が用意した、空のディレクトリも含む
            @file_put_contents("$dir/.htaccess", "Require all denied\n");
            @file_put_contents("$dir/.gitignore", "*\n");
        }
    }

    /** data/ に書き込めないときに使う一時ディレクトリ。設置場所と実行ユーザーごとに分ける。 */
    private static function fallbackDir(): string
    {
        $user = function_exists('posix_geteuid') ? (string) posix_geteuid() : get_current_user();
        return sys_get_temp_dir() . '/certmock-' . substr(sha1(CERTMOCK_DIR . "\0" . $user), 0, 16);
    }

    public function isFallbackDir(): bool
    {
        return dirname($this->file) === self::fallbackDir();
    }

    /** @param array<int|string,mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $type = PDO::PARAM_STR;
            if (is_int($value) || is_bool($value)) {
                $type = PDO::PARAM_INT;
                $value = (int) $value;
            } elseif ($value === null) {
                $type = PDO::PARAM_NULL;
            }
            $stmt->bindValue(is_int($key) ? $key + 1 : $key, $value, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /** @param array<int|string,mixed> $params @return array<string,mixed>|null */
    public function row(string $sql, array $params = []): ?array
    {
        return $this->all($sql, $params)[0] ?? null;
    }

    /**
     * INTEGER と宣言された列は int、それ以外は文字列（または null）で返す。
     * PDO が整数を int で返すのは PHP 8.1 以降だけなので、ここで揃える。
     *
     * @param array<int|string,mixed> $params
     * @return array<int,array<string,mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        $stmt = $this->run($sql, $params);
        $integers = [];
        for ($i = 0; $i < $stmt->columnCount(); $i++) {
            $column = $stmt->getColumnMeta($i);
            if ($column !== false && ($column['sqlite:decl_type'] ?? '') === 'INTEGER') {
                $integers[] = $column['name'];
            }
        }
        $rows = $stmt->fetchAll();
        foreach ($rows as $i => $row) {
            foreach ($integers as $name) {
                if ($row[$name] !== null) {
                    $rows[$i][$name] = (int) $row[$name];
                }
            }
        }
        return $rows;
    }

    /** 先頭の行の先頭の列。行がなければ null。 @param array<int|string,mixed> $params */
    public function value(string $sql, array $params = []): ?string
    {
        $value = $this->run($sql, $params)->fetchColumn();
        return $value === false || $value === null ? null : (string) $value;
    }

    /** @param array<string,mixed> $values */
    public function insert(string $table, array $values): int
    {
        $columns = array_keys($values);
        $this->run(
            "INSERT INTO $table (" . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')',
            $values
        );
        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string,mixed> $values */
    public function update(string $table, int $id, array $values): void
    {
        $sets = [];
        foreach (array_keys($values) as $column) {
            $sets[] = "$column = :$column";
        }
        $this->run("UPDATE $table SET " . implode(', ', $sets) . ' WHERE id = :id', $values + ['id' => $id]);
    }

    /**
     * 書き込みロックを取ってから実行する。例外が出たら変更をすべて取り消す。
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function transaction(callable $fn)
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $fn();
            $this->pdo->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (Throwable $ignored) {
                // SQLite 側で取り消し済みの場合。元の例外を優先する
            }
            throw $e;
        }
    }

    /**
     * トランザクションの一部を実行する。例外が出たら、この部分の変更だけを取り消す。
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function savepoint(callable $fn)
    {
        $this->pdo->exec('SAVEPOINT part');
        try {
            $result = $fn();
            $this->pdo->exec('RELEASE part');
            return $result;
        } catch (Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK TO part');
                $this->pdo->exec('RELEASE part');
            } catch (Throwable $ignored) {
                // SQLite 側でトランザクション全体が取り消された場合。元の例外を優先する
            }
            throw $e;
        }
    }

    /** 削除した分だけファイルを小さくする。ほかのリクエストの処理中などでできなければ、次に削除したときに任せる。 */
    public function vacuum(): void
    {
        try {
            $this->pdo->exec('VACUUM');
        } catch (PDOException $e) {
            error_log("certmock: {$e->getMessage()}");
        }
    }
}
