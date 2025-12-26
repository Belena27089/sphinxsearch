<?php
namespace SphinxSearch\Service;

use PDO;
use PDOException;

class SphinxClient
{
    private PDO $pdo;

    // Индексы из sphinx.conf
    private const INDEX_PREFIX = 'products_prefix';
    private const INDEX_INFIX  = 'products_infix';

    // Веса полей
    private const FIELD_WEIGHTS = 'name=8,reference=6,brand=4,category=3';

    /**
     * @param string $host  – адрес SphinxQL (обычно 127.0.0.1)
     * @param int    $port  – порт SphinxQL (обычно 9306)
     * @param string $index – игнорируется (для обратной совместимости)
     */
    public function __construct(string $host, int $port, string $index = '')
    {
        // В SphinxQL не нужен dbname; укажем charset
        $dsn = "mysql:host={$host};port={$port};charset=utf8";
        try {
            $this->pdo = new PDO($dsn, '', '', [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT            => 2,
            ]);
        } catch (PDOException $e) {
            throw new PDOException('Sphinx connection failed: '.$e->getMessage());
        }
    }

    /** Экранирует спецсимволы Sphinx Extended2 внутри одного токена. */
    private function escapeToken(string $word): string
    {
        return strtr($word, [
            '\\'=>'\\\\','|'=>'\\|','-'=>'\\-','!'=>'\\!','@'=>'\\@','~'=>'\\~','"'=>'\\"',
            '&'=>'\\&','/'=>'\\/','^'=>'\\^','$'=>'\\$','='=>'\\=','<'=>'\\<','>'=>'\\>',
            '('=>'\\(',')'=>'\\)','['=>'\\[',']'=>'\\]','\''=>"\\'"
        ]);
    }

    /**
     * MATCH для фазы 1 (prefix): "начинается с..."
     * Пример: (@name ^кабель* | @brand ^кабель* | @category ^кабель* | @reference ^кабель*)
     */
    private function buildPrefixMatch(string $q): string
    {
        $tokens = preg_split('~\s+~u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
        if (!$tokens) $tokens = [$q];

        $parts = [];
        foreach ($tokens as $t) {
            $t = mb_strtolower($t, 'UTF-8');
            if (mb_strlen($t, 'UTF-8') < 2) continue;
            $et = $this->escapeToken($t);
            $parts[] = "(@name ^{$et}* | @brand ^{$et}* | @category ^{$et}* | @reference ^{$et}*)";
        }
        if (!$parts) {
            $et = $this->escapeToken(mb_strtolower($q, 'UTF-8'));
            return "@(name,brand,category,reference) ^{$et}*";
        }
        return implode(' | ', $parts);
    }

    /**
     * MATCH для фазы 2 (infix): «вхождения внутри» + префикс по reference.
     * Пример: (@(name,brand,category) *кабель* | @reference кабел*)
     */
    private function buildInfixMatch(string $q): string
    {
        $tokens = preg_split('~\s+~u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
        if (!$tokens) $tokens = [$q];

        $clauses = [];
        foreach ($tokens as $t) {
            $t = mb_strtolower($t, 'UTF-8');
            if (mb_strlen($t, 'UTF-8') < 2) continue;
            $et = $this->escapeToken($t);
            $clauses[] = "(@(name,brand,category) *{$et}* | @reference {$et}*)";
        }
        if (!$clauses) {
            $et = $this->escapeToken(mb_strtolower($q, 'UTF-8'));
            return "@(name,brand,category) *{$et}* | @reference {$et}*";
        }
        // AND между токенами повышает точность многословных запросов
        return implode(' & ', $clauses);
    }

    /**
     * Поиск в 2 фазы. Возвращает:
     * [ ['id'=>INT, 'relevance'=>INT], ... ]
     * Приоритизируем точный reference = запрос (exact_ref).
     */
    public function search(string $query, int $limit = 20): array
    {
        $query = trim($query);
        if ($query === '' || mb_strlen($query, 'UTF-8') < 2) return [];

        $limit   = max(1, (int)$limit);
        $results = [];

        // ===== ФАЗА 1: начинается с... (products_prefix)
        $m1 = $this->buildPrefixMatch($query);
        $sql1 = "
            SELECT id,
                   WEIGHT() AS relevance,
                   IF(reference_attr = :qeq, 1, 0) AS exact_ref
            FROM ".self::INDEX_PREFIX."
            WHERE MATCH(:m)
            ORDER BY exact_ref DESC, relevance DESC
            LIMIT :lim
            OPTION field_weights=(".self::FIELD_WEIGHTS.")
        ";
        try {
            $st = $this->pdo->prepare($sql1);
            $st->bindValue(':m',   $m1,                               PDO::PARAM_STR);
            $st->bindValue(':qeq', mb_strtolower($query, 'UTF-8'),    PDO::PARAM_STR);
            $st->bindValue(':lim', $limit,                             PDO::PARAM_INT);
            $st->execute();
            $phase1 = $st->fetchAll();
        } catch (PDOException $e) {
            error_log('[SPHINX][phase1] '.$e->getMessage().' | MATCH='.$m1);
            $phase1 = [];
        }

        $results = $phase1 ?: [];
        $usedIds = $phase1 ? array_map('intval', array_column($phase1, 'id')) : [];

        // ===== ФАЗА 2: вхождения внутри (products_infix), исключаем уже найденные
        $need = $limit - count($results);
        if ($need > 0) {
            $m2    = $this->buildInfixMatch($query);
            $notIn = $usedIds ? ' AND id NOT IN ('.implode(',', $usedIds).')' : '';

            $sql2 = "
                SELECT id,
                       WEIGHT() AS relevance,
                       IF(reference_attr = :qeq, 1, 0) AS exact_ref
                FROM ".self::INDEX_INFIX."
                WHERE MATCH(:m) {$notIn}
                ORDER BY exact_ref DESC, relevance DESC
                LIMIT :lim
                OPTION field_weights=(".self::FIELD_WEIGHTS.")
            ";
            try {
                $st2 = $this->pdo->prepare($sql2);
                $st2->bindValue(':m',   $m2,                               PDO::PARAM_STR);
                $st2->bindValue(':qeq', mb_strtolower($query, 'UTF-8'),    PDO::PARAM_STR);
                $st2->bindValue(':lim', $need,                             PDO::PARAM_INT);
                $st2->execute();
                $phase2 = $st2->fetchAll();
                if ($phase2) $results = array_merge($results, $phase2);
            } catch (PDOException $e) {
                error_log('[SPHINX][phase2] '.$e->getMessage().' | MATCH='.$m2);
            }
        }

        // Возвращаем id+вес (exact_ref уже учтён в ORDER BY)
        return $results;
    }
}
