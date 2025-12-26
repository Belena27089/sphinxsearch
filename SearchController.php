<?php
if (!defined('_PS_VERSION_')) { exit; }

class SearchController extends SearchControllerCore
{
    public function initContent()
    {
        parent::initContent();

        $q = trim((string)Tools::getValue('s', Tools::getValue('search_query', '')));
        if ($q === '') { return; }

        $idLang = (int)$this->context->language->id;
        $idShop = (int)$this->context->shop->id;
        $limit  = (int)($this->context->cookie->nb_item_per_page ?? 24);
        if ($limit < 1) $limit = 24;

        // === 1) Sphinx → кандидаты
        $candIds = [];
        try {
            require_once _PS_MODULE_DIR_.'sphinxsearch/src/Service/SphinxClient.php';
            $host  = Configuration::get('SPHINX_HOST') ?: '127.0.0.1';
            $port  = (int)(Configuration::get('SPHINX_PORT') ?: 9306);
            $index = Configuration::get('SPHINX_INDEX') ?: 'products_index';
            $sphinx = new \SphinxSearch\Service\SphinxClient($host, $port, $index);
            // побольше кандидатов, чтобы было из чего сортировать
            $hits    = $sphinx->search($q, max(200, $limit*5));
            $candIds = array_map('intval', array_column($hits, 'id'));
        } catch (\Throwable $e) {
            // при проблеме с Sphinx — оставляем штатный поиск
            return;
        }
        if (!$candIds) { return; }

        $idList = implode(',', $candIds);

        // === 2) Минимум полей (добавим name/reference для приоритизации)
        $sql = "
            SELECT
                p.id_product,
                0 AS id_product_attribute,
                p.out_of_stock,
                p.id_category_default,
                pl.link_rewrite,
                p.ean13,
                p.minimal_quantity,
                pl.name       AS product_name,
                p.reference   AS reference,
                IFNULL(sa.quantity,0) AS quantity
            FROM `"._DB_PREFIX_."product` p
            INNER JOIN `"._DB_PREFIX_."product_shop` ps
                ON ps.id_product=p.id_product AND ps.id_shop=$idShop AND ps.active=1
            INNER JOIN `"._DB_PREFIX_."product_lang` pl
                ON pl.id_product=p.id_product AND pl.id_lang=$idLang AND pl.id_shop=$idShop
            LEFT JOIN `"._DB_PREFIX_."stock_available` sa
                ON sa.id_product=p.id_product AND sa.id_product_attribute=0 AND sa.id_shop=$idShop
            WHERE p.id_product IN ($idList)
        ";
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($sql) ?: [];
        if (!$rows) { return; }

        // карта позиции «как вернул Sphinx» — на случай одинакового приоритета
        $posMap = [];
        foreach ($candIds as $i => $pid) $posMap[$pid] = $i;

        // === 3) Приоритеты
        $qLower = mb_strtolower($q, 'UTF-8');
        $toks   = preg_split('~\s+~u', $qLower, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $hasVvgTok = false; foreach ($toks as $tk) { if (mb_strpos($tk, 'ввг') === 0) { $hasVvgTok = true; break; } }
        $reKabelVvgTight = '~^кабель\W*ввг\b~u';
        $reVvgAny        = '~\bввг\b~u';
        $reAntiVvg       = '~\b(пввг|апввг)\b~u';
        $isNumericQuery  = (bool)preg_match('~^\s*\d+\s*$~u', $qLower);

        foreach ($rows as &$r) {
            $ref = mb_strtolower((string)$r['reference'], 'UTF-8');
            $nam = mb_strtolower((string)$r['product_name'], 'UTF-8');
            $prio = 0;

            if (preg_match($reKabelVvgTight, $nam) === 1)               $prio = 6; // «кабель ввг…» в начале name
            elseif ($ref !== '' && $ref === $qLower)                    $prio = 5; // точный артикул
            elseif ($ref !== '' && mb_strpos($ref, $qLower) === 0)      $prio = 4; // артикул начинается с запроса
            elseif (mb_strpos($nam, $qLower) === 0)                     $prio = 3; // название начинается с запроса
            elseif ($isNumericQuery && $ref !== '' && mb_strpos($ref,$qLower)!==false) $prio = 2; // цифры внутри артикула
            elseif ($hasVvgTok && preg_match($reVvgAny, $nam) === 1)    $prio = 1; // просто встречается «ввг»

            if ($hasVvgTok && preg_match($reAntiVvg, $nam) === 1) $prio = max(-1, $prio-1); // ПвВГ/АПвВГ — легкий штраф

            $r['_prio'] = $prio;
            $r['_pos']  = $posMap[(int)$r['id_product']] ?? 999999;
        }
        unset($r);

        usort($rows, function ($a,$b) {
            if ($a['_prio'] !== $b['_prio']) return $b['_prio'] <=> $a['_prio'];
            if ((int)$a['quantity'] !== (int)$b['quantity']) return (int)$b['quantity'] <=> (int)$a['quantity'];
            return $a['_pos'] <=> $b['_pos'];
        });

        // === 4) Debug JSON (для быстрой диагностики из консоли)
        if ((int)Tools::getValue('dbg') === 1) {
            header('Content-Type: application/json; charset=UTF-8');
            $top = array_slice($rows, 0, 20);
            $out = [];
            foreach ($top as $r) {
                $out[] = [
                    'prio'      => (int)$r['_prio'],
                    'reference' => (string)$r['reference'],
                    'name'      => (string)$r['product_name'],
                    'qty'       => (int)$r['quantity'],
                ];
            }
            die(json_encode($out, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        }

        // === 5) Берем только верхние N и даём теме «как обычно»
        $rows = array_slice($rows, 0, $limit);
        $products = Product::getProductsProperties($idLang, $rows);

        $this->context->smarty->assign([
            'products'      => $products,
            'nb_products'   => count($products),
            'search_query'  => $q,
            'count'         => count($products),
            'n'             => $limit,
            'p'             => 1,
            'pages_nb'      => 1,
            'nArray'        => [$limit],
            'nArrayNbItems' => $limit,
        ]);

        $this->setTemplate('catalog/listing/search.tpl');
    }
}
