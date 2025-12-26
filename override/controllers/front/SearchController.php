<?php
/**
 * Полный поиск по каталогу через SphinxQL.
 * Ранжирование совпадает с AJAX.
 */

if (!defined('_PS_VERSION_')) { exit; }

class SphinxSearchSearchModuleFrontController extends ModuleFrontController
{
    private const PER_PAGE       = 20;
    private const FIELD_WEIGHTS  = 'name=8,reference=6,brand=4,category=3';

    public function initContent()
    {
        parent::initContent();

        $query = trim((string)Tools::getValue('s', Tools::getValue('q', '')));
        $page  = max(1, (int)Tools::getValue('p', 1));
        $per   = (int)Configuration::get('PS_PRODUCTS_PER_PAGE') ?: self::PER_PAGE;

        if ($query === '') {
            return $this->assignAndDisplay([], 0, $page, $per, $query);
        }

        [$allIds, $posById] = $this->sphinxRankedIds($query, 5000);
        if (!$allIds) {
            return $this->assignAndDisplay([], 0, $page, $per, $query);
        }

        $rows   = $this->loadProductsRows($allIds);
        $ranked = $this->rankAndOrder($rows, $query, $posById);

        $total  = count($ranked);
        $offset = ($page - 1) * $per;
        $pageRows = array_slice($ranked, $offset, $per);

        $products = $this->buildProductsForTemplate($pageRows);
        $this->assignAndDisplay($products, $total, $page, $per, $query);
    }

    /** ---------- Sphinx (prefix → infix) ---------- */
    private function sphinxRankedIds(string $q, int $limit): array
    {
        $pdo = new PDO('mysql:host=127.0.0.1;port=9306;charset=utf8', '', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $m1 = $this->buildPrefixMatch($q);
        $sql1 = "
            SELECT id, WEIGHT() AS w, IF(reference_attr=:q,1,0) AS exact_ref
            FROM products_index
            WHERE MATCH(:m)
            ORDER BY exact_ref DESC, w DESC
            LIMIT :lim
            OPTION field_weights=(".self::FIELD_WEIGHTS.")
        ";
        $st1 = $pdo->prepare($sql1);
        $st1->bindValue(':m', $m1, PDO::PARAM_STR);
        $st1->bindValue(':q', mb_strtolower($q,'UTF-8'), PDO::PARAM_STR);
        $st1->bindValue(':lim', $limit, PDO::PARAM_INT);
        $st1->execute();
        $rows1 = $st1->fetchAll();

        $ids = []; $pos = [];
        foreach ($rows1 as $i=>$r) { $id=(int)$r['id']; if(!isset($pos[$id])) {$pos[$id]=$i; $ids[]=$id;} }

        if (count($ids) < $limit) {
            $need = $limit - count($ids);
            $m2 = $this->buildInfixMatch($q);
            $notIn = $ids ? ' AND id NOT IN ('.implode(',', $ids).')' : '';
            $sql2 = "
                SELECT id, WEIGHT() AS w, IF(reference_attr=:q,1,0) AS exact_ref
                FROM products_infix
                WHERE MATCH(:m) {$notIn}
                ORDER BY exact_ref DESC, w DESC
                LIMIT :lim
                OPTION field_weights=(".self::FIELD_WEIGHTS.")
            ";
            $st2 = $pdo->prepare($sql2);
            $st2->bindValue(':m', $m2, PDO::PARAM_STR);
            $st2->bindValue(':q', mb_strtolower($q,'UTF-8'), PDO::PARAM_STR);
            $st2->bindValue(':lim', $need, PDO::PARAM_INT);
            $st2->execute();
            $rows2 = $st2->fetchAll();

            $base = count($pos);
            foreach ($rows2 as $j=>$r) { $id=(int)$r['id']; if(!isset($pos[$id])) {$pos[$id]=$base+$j; $ids[]=$id;} }
        }

        return [$ids, $pos];
    }

    private function buildPrefixMatch(string $q): string
    {
        $tokens = preg_split('~\s+~u', trim($q), -1, PREG_SPLIT_NO_EMPTY) ?: [$q];
        $parts  = [];
        foreach ($tokens as $t) {
            $t = mb_strtolower($t,'UTF-8');
            if (mb_strlen($t,'UTF-8') < 2) continue;
            $et = $this->escapeSphinx($t);
            $parts[] = "(@name ^{$et}* | @brand ^{$et}* | @category ^{$et}* | @reference ^{$et}*)";
        }
        if (!$parts) {
            $et = $this->escapeSphinx(mb_strtolower($q,'UTF-8'));
            $parts[] = "(@name ^{$et}* | @brand ^{$et}* | @category ^{$et}* | @reference ^{$et}*)";
        }
        return implode(' | ', $parts);
    }

    private function buildInfixMatch(string $q): string
    {
        $tokens = preg_split('~\s+~u', trim($q), -1, PREG_SPLIT_NO_EMPTY) ?: [$q];
        $clauses = [];
        foreach ($tokens as $t) {
            $t = mb_strtolower($t,'UTF-8');
            if (mb_strlen($t,'UTF-8') < 2) continue;
            $et = $this->escapeSphinx($t);
            $clauses[] = "(@(name,brand,category) *{$et}* | @reference {$et}*)";
        }
        if (!$clauses) {
            $et = $this->escapeSphinx(mb_strtolower($q,'UTF-8'));
            return "@(name,brand,category) *{$et}* | @reference {$et}*";
        }
        return implode(' & ', $clauses);
    }

    private function escapeSphinx(string $t): string
    {
        return strtr($t, [
            '('=>'\\(', ')'=>'\\)', '|' =>'\\|', '-' =>'\\-',
            '!' =>'\\!', '@'=>'\\@', '~'=>'\\~', '"'=>'\\"',
            '&'=>'\\&', '/' =>'\\/', '^'=>'\\^', '$'=>'\\$',
            '='=>'\\=', '<'=>'\\<', '>'=>'\\>', '\''=>"\\'"
        ]);
    }

    private function loadProductsRows(array $ids): array
    {
        if (!$ids) return [];
        $langId = (int)$this->context->language->id;
        $shopId = (int)$this->context->shop->id;
        $idList = implode(',', array_map('intval', $ids));

        $sql = "
            SELECT
                p.id_product,
                pl.name                 AS product_name,
                p.reference,
                p.price,
                pl.link_rewrite         AS product_rewrite,
                m.id_manufacturer,
                m.name                  AS manufacturer_name,
                cp.id_category          AS category_id,
                cl.name                 AS category_name,
                cl.link_rewrite         AS category_rewrite,
                IFNULL(sa.quantity, 0)  AS quantity
            FROM `"._DB_PREFIX_."product` p
            LEFT JOIN `"._DB_PREFIX_."product_lang` pl
                   ON p.id_product = pl.id_product AND pl.id_lang = {$langId}
            LEFT JOIN `"._DB_PREFIX_."manufacturer` m
                   ON p.id_manufacturer = m.id_manufacturer
            LEFT JOIN `"._DB_PREFIX_."category_product` cp
                   ON p.id_product = cp.id_product
                  AND cp.id_category = p.id_category_default
            LEFT JOIN `"._DB_PREFIX_."category_lang` cl
                   ON cp.id_category = cl.id_category AND cl.id_lang = {$langId}
            LEFT JOIN `"._DB_PREFIX_."stock_available` sa
                   ON p.id_product = sa.id_product
                  AND sa.id_product_attribute = 0
                  AND sa.id_shop = {$shopId}
            WHERE p.active = 1
              AND p.id_product IN ({$idList})
        ";
        return Db::getInstance()->executeS($sql) ?: [];
    }

    private function rankAndOrder(array $rows, string $q, array $posById): array
    {
        $ranked = [];
        foreach ($rows as $row) {
            $ranked[] = [$this->rankRow($row, $q), (int)$row['quantity'], ($posById[(int)$row['id_product']] ?? PHP_INT_MAX), (int)$row['id_product'], $row];
        }
        usort($ranked, function($a,$b){
            return $a[0] <=> $b[0] ?: $b[1] <=> $a[1] ?: $a[2] <=> $b[2] ?: $a[3] <=> $b[3];
        });
        return array_map(fn($x)=>$x[4], $ranked);
    }

    private function rankRow(array $row, string $q): int
    {
        $canon = function (string $s): string {
            $s = mb_strtolower($s, 'UTF-8');
            $s = preg_replace('~[^0-9a-zа-яё]+~u', ' ', $s);
            $s = trim(preg_replace('~\s+~u', ' ', $s));
            return $s;
        };

        $qCanon   = $canon($q);
        $refCanon = $canon((string)$row['reference']);
        $name     = mb_strtolower((string)$row['product_name'], 'UTF-8');

        if ($refCanon !== '' && $refCanon === $qCanon)           return 0;
        if ($refCanon !== '' && mb_strpos($refCanon, $qCanon)===0) return 1;

        if ($qCanon !== '') {
            $re = '~\b'.preg_quote($qCanon, '~').'\b~u';
            if (preg_match($re, $name)) return 1;
            $first = explode(' ', $qCanon, 2)[0];
            if ($first && mb_strpos($name, $first) === 0) return 2;
            if (mb_strpos($name, $qCanon) !== false) return 3;
        }
        return 4;
    }

    private function buildProductsForTemplate(array $rows): array
    {
        $langId = (int)$this->context->language->id;
        $out = [];
        foreach ($rows as $row) {
            $id  = (int)$row['id_product'];
            $img = '';
            if ($cover = Image::getCover($id)) {
                if (!empty($cover['id_image'])) {
                    $img = $this->context->link->getImageLink(
                        $row['product_rewrite'], $cover['id_image'], 'home_default'
                    );
                }
            }
            $out[] = [
                'id_product'   => $id,
                'name'         => $row['product_name'],
                'reference'    => $row['reference'],
                'price'        => Product::getPriceStatic($id, true),
                'link'         => $this->context->link->getProductLink(
                    $id, $row['product_rewrite'], null, null, $langId
                ),
                'manufacturer' => $row['manufacturer_name'],
                'category'     => $row['category_name'],
                'quantity'     => (int)$row['quantity'],
                'cover'        => $img,
            ];
        }
        return $out;
    }

    private function assignAndDisplay(array $products, int $total, int $page, int $per, string $query)
    {
        $this->context->smarty->assign([
            'products'       => $products,
            'nbProducts'     => $total,
            'search_query'   => $query,
            'p'              => $page,
            'n'              => $per,
            'instant_search' => false,
            'homeSize'       => Image::getSize('home_default'),
        ]);
        $this->setTemplate('module:sphinxsearch/views/templates/front/search.tpl');
    }
}
