<?php
if (!defined('_PS_VERSION_')) { exit; }

class SphinxSearchAjaxsearchModuleFrontController extends ModuleFrontController
{
    public $ajax = true;

    public function initContent()
    {
        parent::initContent();

        if ((int)Tools::getValue('add', 0) === 1) {
            $idProduct = (int)Tools::getValue('id_product');
            $qty       = max(1, (int)Tools::getValue('qty', 1));
            $this->context->cart->updateQty($qty, $idProduct);
            header('Content-Type: application/json; charset=UTF-8');
            die(json_encode(['success' => true]));
        }

        $q = trim((string)Tools::getValue('q', ''));
        if ($q === '') {
            return $this->respond([], [], [], $q);
        }

        try {
            $ids = $this->sphinxSuggestIds($q, 20);
        } catch (\Throwable $e) {
            return $this->respond([], [], [], $q);
        }

        if (!$ids) {
            return $this->respond([], [], [], $q);
        }

        $langId = (int)$this->context->language->id;
        $shopId = (int)$this->context->shop->id;
        $idList = implode(',', array_map('intval', $ids));

        $sql = "
            SELECT
                p.id_product,
                pl.name AS product_name,
                p.reference,
                p.price,
                pl.link_rewrite AS product_rewrite,
                m.id_manufacturer,
                m.name AS manufacturer_name,
                cp.id_category AS category_id,
                cl.name AS category_name,
                cl.link_rewrite AS category_rewrite,
                IFNULL(sa.quantity,0) AS quantity
            FROM `"._DB_PREFIX_."product` p
            INNER JOIN `"._DB_PREFIX_."product_shop` ps
              ON ps.id_product = p.id_product
             AND ps.id_shop = {$shopId}
             AND ps.active = 1
            LEFT JOIN `"._DB_PREFIX_."product_lang` pl
              ON p.id_product = pl.id_product
             AND pl.id_lang = {$langId}
             AND pl.id_shop = {$shopId}
            LEFT JOIN `"._DB_PREFIX_."manufacturer` m
              ON p.id_manufacturer = m.id_manufacturer
            LEFT JOIN `"._DB_PREFIX_."category_product` cp
              ON p.id_product = cp.id_product
             AND cp.id_category = p.id_category_default
            LEFT JOIN `"._DB_PREFIX_."category_lang` cl
              ON cp.id_category = cl.id_category
             AND cl.id_lang = {$langId}
            LEFT JOIN `"._DB_PREFIX_."stock_available` sa
              ON p.id_product = sa.id_product
             AND sa.id_product_attribute = 0
             AND sa.id_shop = {$shopId}
            WHERE p.id_product IN ({$idList})
        ";
        $rows = Db::getInstance()->executeS($sql) ?: [];

        // локальный переранкер
        [$hlFn, $rawTokens] = $this->makeHighlighter($q);
        $normFirst  = $this->normToken($rawTokens[0] ?? '');
        $normTokens = array_values(array_filter(array_map([$this,'normToken'], $rawTokens)));

        $pos = array_flip($ids);
        $score = function(array $row) use ($normFirst, $normTokens) {
            $n = $this->normText((string)$row['product_name']);
            $s = 0;
            if ($normFirst !== '' && mb_strpos($n, $normFirst) === 0) $s += 100;
            $allIn = true; $posSum = 0; $foundCnt = 0;
            foreach ($normTokens as $t) {
                $p = ($t==='') ? false : mb_strpos($n, $t);
                if ($p === false) { $allIn = false; continue; }
                $foundCnt++; $posSum += (int)$p;
            }
            if ($foundCnt) $s += 10*$foundCnt;
            if ($allIn && $foundCnt) $s += 30;
            $s -= min($posSum, 9999);
            return $s;
        };
        usort($rows, function ($a, $b) use ($score, $pos) {
            $sa = $score($a); $sb = $score($b);
            if ($sa !== $sb) return ($sb <=> $sa);
            $ia = $pos[(int)$a['id_product']] ?? 999999;
            $ib = $pos[(int)$b['id_product']] ?? 999999;
            return $ia <=> $ib;
        });

        $results = [];
        $brandsIndex = [];
        $categoriesIndex = [];

        foreach ($rows as $row) {
            $id  = (int)$row['id_product'];
            $qty = (int)$row['quantity'];

            $productUrl = $this->context->link->getProductLink(
                $id, $row['product_rewrite'], null, null, (int)$this->context->language->id
            );
            $brandUrl = $row['id_manufacturer']
                ? $this->context->link->getManufacturerLink($row['id_manufacturer'], null, null, null, (int)$this->context->language->id)
                : '';
            $categoryUrl = $row['category_id']
                ? $this->context->link->getCategoryLink($row['category_id'], $row['category_rewrite'])
                : '';

            $imageUrl = '';
            if ($cover = Image::getCover($id)) {
                if (!empty($cover['id_image'])) {
                    $imageUrl = $this->context->link->getImageLink(
                        $row['product_rewrite'], $cover['id_image'], 'cart_default'
                    );
                }
            }

            $addToCartUrl = $this->context->link->getModuleLink(
                $this->module->name, 'ajaxsearch',
                ['add'=>1,'id_product'=>$id,'qty'=>1,'ajax'=>1], true
            );

            $name        = (string)$row['product_name'];
            $reference   = (string)$row['reference'];
            $brandName   = (string)$row['manufacturer_name'];
            $categoryName= (string)$row['category_name'];

            $results[] = [
                'id_product'       => $id,
                'name'             => $name,
                'name_hl'          => $hlFn($name),
                'reference'        => $reference,
                'reference_hl'     => $hlFn($reference),
                'price'            => (string)$row['price'],
                'url'              => $productUrl,
                'image'            => $imageUrl,
                'quantity'         => $qty,
                'availability'     => $qty > 0 ? 'В наличии' : 'Под заказ',
                'add_to_cart_url'  => $addToCartUrl,
                'manufacturer'     => [
                    'id'   => (int)$row['id_manufacturer'],
                    'name' => $brandName,
                    'name_hl' => $hlFn($brandName),
                    'url'  => $brandUrl,
                ],
                'category'         => [
                    'id'   => (int)$row['category_id'],
                    'name' => $categoryName,
                    'name_hl' => $hlFn($categoryName),
                    'url'  => $categoryUrl,
                ],
            ];

            if ($row['id_manufacturer'] && !isset($brandsIndex[$row['id_manufacturer']])) {
                $brandsIndex[$row['id_manufacturer']] = [
                    'id'   => (int)$row['id_manufacturer'],
                    'name' => $brandName,
                    'name_hl' => $hlFn($brandName),
                    'url'  => $brandUrl,
                ];
            }
            if ($row['category_id'] && !isset($categoriesIndex[$row['category_id']])) {
                $categoriesIndex[$row['category_id']] = [
                    'id'   => (int)$row['category_id'],
                    'name' => $categoryName,
                    'name_hl' => $hlFn($categoryName),
                    'url'  => $categoryUrl,
                ];
            }
        }

        return $this->respond($results, array_values($brandsIndex), array_values($categoriesIndex), $q, $rawTokens);
    }

    /** Главный подбор ID */
    private function sphinxSuggestIds(string $q, int $limit = 10): array
    {
        $limit  = max(1, (int)$limit);
        $qLower = mb_strtolower(trim($q), 'UTF-8');
        if ($qLower === '') return [];

        // короткие латинские токены: сперва строгий ASCII-LIKE в БД (лат ≠ кир)
        if ($this->isShortLatin($qLower)) {
            $ids = $this->mysqlAsciiFallback($qLower, $limit);
            // если мало — добавим таргетированным запросом в Sphinx
            try {
                $pdo = new PDO('mysql:host=127.0.0.1;port=9306;charset=utf8', '', '', [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);
                $more = $this->shortLatinSphinxBoost($qLower, $pdo, max(200, $limit*5));
            } catch (\Throwable $e) { $more = []; }
            if ($more) {
                $u = [];
                foreach (array_merge($ids, $more) as $id) { $u[$id]=true; if (count($u)>=$limit) break; }
                return array_keys($u);
            }
            return array_slice($ids, 0, $limit);
        }

        $pdo = new PDO('mysql:host=127.0.0.1;port=9306;charset=utf8', '', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $raw = preg_split('~[^\p{L}\p{N}×xX.,]+~u', $qLower, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$raw) return [];

        $tokens = [];
        foreach ($raw as $t) {
            $vars = $this->tokenVariantsSafe($t);
            if ($vars) $tokens[] = $vars;
        }
        if (!$tokens) return [];
        $allTokens = $tokens;

        $ids = [];
        $push = function(array $rows) use (&$ids, $limit) {
            foreach ($rows as $r) {
                $id = (int)$r['id'];
                if (!isset($ids[$id])) {
                    $ids[$id] = true;
                    if (count($ids) >= $limit) break;
                }
            }
        };

        // 0) reference приоритетно
        try {
            $qEsc = $this->escapeSphinx($qLower);
            $m0 = '@reference "'.$qEsc.'" | @reference '.$qEsc.'*';
            $st = $pdo->prepare("
                SELECT id, WEIGHT() AS w, IF(reference_attr=:qeq,1,0) AS exact_ref
                FROM products_index
                WHERE MATCH(:m)
                ORDER BY exact_ref DESC, w DESC
                LIMIT :lim
                OPTION field_weights=(name=16,reference=32,brand=4,category=3)
            ");
            $st->bindValue(':m',   $m0, PDO::PARAM_STR);
            $st->bindValue(':qeq', $qLower, PDO::PARAM_STR);
            $st->bindValue(':lim', max(10, $limit), PDO::PARAM_INT);
            $st->execute();
            $push($st->fetchAll());
            if (count($ids) >= $limit) return array_keys($ids);
        } catch (\Throwable $e) {}

        // A) name начинается с 1-го токена + инфиксы
        $tA = $allTokens;
        $first = array_shift($tA);
        $firstOr = [];
        foreach ($first as $v) $firstOr[] = '@name ^"'.$this->escapeSphinx($v).'"';
        $parts = ['('.implode(' | ', $firstOr).')'];
        foreach ($tA as $vars) {
            $or = [];
            foreach ($vars as $v) {
                $e = $this->escapeSphinx($v);
                $or[] = '@name *'.$e.'* | @name "'.$e.'"';
            }
            if ($or) $parts[] = '('.implode(' | ', $or).')';
        }
        if ($parts) {
            $mA = implode(' & ', $parts);
            $st = $pdo->prepare("
                SELECT id, WEIGHT() w
                FROM products_index
                WHERE MATCH(:m)
                ORDER BY w DESC
                LIMIT :lim
                OPTION field_weights=(name=32,reference=18,brand=6,category=4)
            ");
            $st->bindValue(':m',   $mA, PDO::PARAM_STR);
            $st->bindValue(':lim', max(200, $limit*5), PDO::PARAM_INT);
            $st->execute();
            $push($st->fetchAll());
            if (count($ids) >= $limit) return array_keys($ids);
        }

        // A2) фраза по name
        $ph = array_unique([$qLower, str_replace(',', '.', $qLower), str_replace('.', ',', $qLower)]);
        $phOr = [];
        foreach ($ph as $p) { $phOr[] = '@name "'.$this->escapeSphinx($p).'"*'; }
        if ($phOr) {
            $mA2 = '('.implode(') | (', $phOr).')';
            $st = $pdo->prepare("
                SELECT id, WEIGHT() w
                FROM products_index
                WHERE MATCH(:m)
                ORDER BY w DESC
                LIMIT :lim
                OPTION field_weights=(name=28,reference=18,brand=6,category=4)
            ");
            $st->bindValue(':m',   $mA2, PDO::PARAM_STR);
            $st->bindValue(':lim', max(200, $limit*5), PDO::PARAM_INT);
            $st->execute();
            $push($st->fetchAll());
            if (count($ids) >= $limit) return array_keys($ids);
        }

        // D1) AND по name
        $gName = [];
        foreach ($allTokens as $vars) {
            $or = [];
            foreach ($vars as $v) { $e = $this->escapeSphinx($v); $or[]='@name *'.$e.'* | @name "'.$e.'"'; }
            if ($or) $gName[] = '('.implode(' | ', $or).')';
        }
        if ($gName) {
            $mN = implode(' & ', $gName);
            $st = $pdo->prepare("
                SELECT id, WEIGHT() w
                FROM products_index
                WHERE MATCH(:m)
                ORDER BY w DESC
                LIMIT :lim
                OPTION field_weights=(name=24,reference=16,brand=6,category=4)
            ");
            $st->bindValue(':m',   $mN, PDO::PARAM_STR);
            $st->bindValue(':lim', max(200,$limit*5), PDO::PARAM_INT);
            $st->execute();
            $push($st->fetchAll());
            if (count($ids) >= $limit) return array_keys($ids);
        }

        // D1') 1-й обязат., 2-й обязат. если длина≥2 или число
        $must=[]; $opt=[]; $i=0;
        foreach ($allTokens as $vars) {
            $i++;
            $isShort = true; $hasDigit=false;
            foreach ($vars as $v) { if (mb_strlen($v,'UTF-8')>=2) $isShort=false; if (preg_match('~\d~u',$v)) $hasDigit=true; }
            $or=[]; foreach ($vars as $v){ $e=$this->escapeSphinx($v); $or[]='@name *'.$e.'* | @name "'.$e.'"'; }
            if (!$or) continue;
            $cl = '('.implode(' | ', $or).')';
            if ($i===1) $must[]=$cl;
            elseif ($i===2 && (!$isShort || $hasDigit)) $must[]=$cl;
            else $opt[]=$cl;
        }
        if ($must) {
            $mR = implode(' & ', $must);
            if ($opt) $mR .= ' & ('.implode(' | ', $opt).' | "")';
            $st = $pdo->prepare("
                SELECT id, WEIGHT() w
                FROM products_index
                WHERE MATCH(:m)
                ORDER BY w DESC
                LIMIT :lim
                OPTION field_weights=(name=22,reference=14,brand=6,category=4)
            ");
            $st->bindValue(':m',   $mR, PDO::PARAM_STR);
            $st->bindValue(':lim', max(200,$limit*5), PDO::PARAM_INT);
            $st->execute();
            $push($st->fetchAll());
            if (count($ids) >= $limit) return array_keys($ids);
        }

        // D2) AND по всем полям
        $gAll = [];
        foreach ($allTokens as $vars) {
            $or=[]; foreach ($vars as $v){ $e=$this->escapeSphinx($v); $or[]='@(name,brand,category,reference) *'.$e.'* | @(name,brand,category,reference) "'.$e.'"'; }
            if ($or) $gAll[]='('.implode(' | ',$or).')';
        }
        if ($gAll) {
            $mAll = implode(' & ', $gAll);
            $st = $pdo->prepare("
                SELECT id, WEIGHT() w
                FROM products_index
                WHERE MATCH(:m)
                ORDER BY w DESC
                LIMIT :lim
                OPTION field_weights=(name=20,reference=16,brand=6,category=4)
            ");
            $st->bindValue(':m',   $mAll, PDO::PARAM_STR);
            $st->bindValue(':lim', max(200,$limit*5), PDO::PARAM_INT);
            $st->execute();
            $push($st->fetchAll());
        }

        // F) простой инфикс по name
        if (!count($ids)) {
            $nm=[]; foreach ($allTokens as $vars){ $or=[]; foreach ($vars as $v){ $or[]='@name *'.$this->escapeSphinx($v).'*'; } if ($or) $nm[]='('.implode(' | ',$or).')'; }
            if ($nm) {
                $mS = implode(' & ', $nm);
                $st = $pdo->prepare("
                    SELECT id, WEIGHT() w
                    FROM products_index
                    WHERE MATCH(:m)
                    ORDER BY w DESC
                    LIMIT :lim
                    OPTION field_weights=(name=18,reference=12,brand=6,category=4)
                ");
                $st->bindValue(':m',   $mS, PDO::PARAM_STR);
                $st->bindValue(':lim', max(200,$limit*5), PDO::PARAM_INT);
                $st->execute();
                $push($st->fetchAll());
            }
        }

        return array_keys($ids);
    }

    /** таргет-буст в Sphinx для коротких латинских запросов (u / uv / usb …) */
    private function shortLatinSphinxBoost(string $qLower, \PDO $pdo, int $limit): array
    {
        $pats = [];
        if ($qLower === 'u') {
            $pats = [
                '@name "^u/"', '@name " u/"', '@name "u/utp"', '@name "utp"',
                '@name "u/ftp"', '@name "ftp"', '@reference "u/utp"', '@reference "utp"'
            ];
        } elseif ($qLower === 'uv') {
            $pats = [
                '@name "(uv)"', '@name " uv "', '@name "uv-"', '@name "/uv"', '@name "uv,"', '@reference "uv"'
            ];
        } else {
            $e = $this->escapeSphinx($qLower);
            $pats = ['@name "'.$e.'"', '@reference "'.$e.'"'];
        }
        $m = '('.implode(') | (', $pats).')';
        $st = $pdo->prepare("
            SELECT id, WEIGHT() w
            FROM products_index
            WHERE MATCH(:m)
            ORDER BY w DESC
            LIMIT :lim
            OPTION field_weights=(name=40,reference=30,brand=4,category=3)
        ");
        $st->bindValue(':m',   $m, PDO::PARAM_STR);
        $st->bindValue(':lim', $limit, PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll() ?: [];
        $ids = [];
        foreach ($rows as $r) { $ids[(int)$r['id']] = true; if (count($ids) >= $limit) break; }
        return array_keys($ids);
    }

    /** короткий латинский запрос (1–3 символа, есть латиница) */
    private function isShortLatin(string $q): bool
    {
        return (bool)(preg_match('~^[a-z0-9\/\-\.\(\)]{1,3}$~i', $q) && preg_match('~[a-z]~', $q));
    }

    /** строгий ASCII-LIKE: сравнение в нижнем регистре + бинарная коллация, чтобы лат ≠ кир */
    private function mysqlAsciiFallback(string $needle, int $limit): array
    {
        $limit = max(1, (int)$limit);
        $langId = (int)$this->context->language->id;
        $shopId = (int)$this->context->shop->id;

        $needleLC = Tools::strtolower($needle);
        $like      = '%'.pSQL($needleLC, true).'%';
        $likeStart = pSQL($needleLC, true).'%';

        $sql = "
            SELECT p.id_product
            FROM `"._DB_PREFIX_."product` p
            INNER JOIN `"._DB_PREFIX_."product_shop` ps
              ON ps.id_product=p.id_product AND ps.id_shop={$shopId} AND ps.active=1
            LEFT JOIN `"._DB_PREFIX_."product_lang` pl
              ON pl.id_product=p.id_product AND pl.id_lang={$langId} AND pl.id_shop={$shopId}
            LEFT JOIN `"._DB_PREFIX_."manufacturer` m
              ON m.id_manufacturer=p.id_manufacturer
            WHERE LOWER(pl.name)      COLLATE utf8mb4_bin LIKE '{$like}'
               OR LOWER(p.reference)  COLLATE utf8mb4_bin LIKE '{$like}'
               OR LOWER(m.name)       COLLATE utf8mb4_bin LIKE '{$like}'
            ORDER BY
                (LOWER(pl.name)     COLLATE utf8mb4_bin LIKE '{$likeStart}') DESC,
                (LOWER(p.reference) COLLATE utf8mb4_bin LIKE '{$likeStart}') DESC,
                (LOWER(pl.name)     COLLATE utf8mb4_bin LIKE '%u/%') DESC,
                (LOWER(pl.name)     COLLATE utf8mb4_bin LIKE '%u/utp%') DESC,
                (LOWER(pl.name)     COLLATE utf8mb4_bin LIKE '%uv%') DESC,
                LOCATE('".pSQL($needleLC, true)."', LOWER(pl.name)),
                LOCATE('".pSQL($needleLC, true)."', LOWER(p.reference))
            LIMIT {$limit}
        ";
        $rows = Db::getInstance()->executeS($sql) ?: [];
        return array_map(function($r){ return (int)$r['id_product']; }, $rows);
    }

    /** безопасные варианты токена: ×↔x, ,↔., ё→е; x↔х только в числовых размерах */
    private function tokenVariantsSafe(string $t): array
    {
        $t = mb_strtolower(trim($t), 'UTF-8');
        if ($t === '') return [];

        $set = [];
        $add = function(string $v) use (&$set){ if($v!=='' && !isset($set[$v])) $set[$v]=true; };

        $base = str_replace(['×'], 'x', $t);
        $base = str_replace('ё','е',$base);
        $add($base);
        $add(str_replace(',', '.', $base));
        $add(str_replace('.', ',', $base));

        if (preg_match('~\d+[xх]\d+([.,]\d+)?~u', $base)) {
            $v1 = str_replace('x','х',$base);
            $v2 = str_replace('х','x',$base);
            foreach ([$v1,$v2] as $v) {
                $add($v);
                $add(str_replace(',', '.', $v));
                $add(str_replace('.', ',', $v));
            }
        }

        return array_keys($set);
    }

    private function escapeSphinx(string $t): string
    {
        return strtr($t, [
            '\\'=>'\\\\','|'=>'\\|','-'=>'\\-','!'=>'\\!','@'=>'\\@','~'=>'\\~','"'=>'\\"',
            '&'=>'\\&','/'=>'\\/','^'=>'\\^','$'=>'\\$','='=>'\\=','<'=>'\\<','>'=>'\\>',
            '('=>'\\(',')'=>'\\)','['=>'\\[',']'=>'\\]','\''=>"\\'"
        ]);
    }

    private function makeHighlighter(string $q): array
    {
        $qLower = mb_strtolower(trim($q), 'UTF-8');
        $raw = preg_split('~[^\p{L}\p{N}×xX.,]+~u', $qLower, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $alts = [];
        foreach ($raw as $t) {
            foreach ($this->tokenVariantsSafe($t) as $v) $alts[] = preg_quote($v, '~');
        }
        $alts = array_values(array_unique($alts));
        $rx = $alts ? '~(' . implode('|', $alts) . ')~iu' : null;

        $fn = function(string $s) use ($rx) {
            if (!$rx) return $s;
            return preg_replace($rx, '<mark>$1</mark>', $s);
        };
        return [$fn, $raw];
    }

    private function normText(string $s): string
    {
        $s = mb_strtolower($s,'UTF-8');
        $s = strtr($s, ['ё'=>'е','×'=>'x']);
        $s = preg_replace('~\s+~u',' ', $s);
        return $s;
    }
    private function normToken(string $s): string
    {
        return trim($this->normText($s));
    }

    private function respond(array $products, array $manufacturers, array $categories, string $q = '', array $rawTokens = [])
    {
        header('Content-Type: application/json; charset=UTF-8');
        die(json_encode([
            'query'         => $q,
            'tokens'        => $rawTokens,
            'products'      => $products,
            'manufacturers' => $manufacturers,
            'categories'    => $categories,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
