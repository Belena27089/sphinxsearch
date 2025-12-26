Ниже приведён развернутый чек-лист и пошаговый план по созданию модуля «Sphinx Search» для PrestaShop, подключению Sphinx/Manticore на сервере, созданию переопределения (override) стандартного поиска и установке готового решения на другой магазин. В качестве основы используется содержимое вашего README (которое вы присылали ранее).

---

## 1. Обзор решения и основные этапы

1. **Подготовка сервера**
   1.1. Уточнение системных требований (Linux, PHP, MySQL, PrestaShop).
   1.2. Установка и настройка Sphinx (или форка Manticore).
   1.3. Создание конфигурации индекса и первичная индексация.

2. **Разработка модуля**
   2.1. Структура папок и файлов модуля.
   2.2. Файл `config.xml` (и при необходимости локализация `config_ru.xml`).
   2.3. Главный PHP-класс модуля `sphinxsearch.php`.
   2.4. Служебный класс-клиент `SphinxClient.php` (отправка запросов в SphinxQL).
   2.5. Контроллер AJAX-поиска `ajaxsearch.php`.
   2.6. Шаблон поиска `searchbar.tpl` (хук для вывода поля поиска и AJAX-результатов).
   2.7. CSS и JS для AJAX-выпадающего списка: `ajax-search.css` и `ajax-search.js`.

3. **Переопределение (override) стандартного поведения поиска**
   3.1. Решение о том, будет ли модуль только дополнять AJAX-поиск или полностью заменять фронтальный SearchController.
   3.2. Если необходимо полностью переопределить `/search`, создаётся override класса `SearchController.php` (либо используется хук `hookModuleRoutes` и маршрут, чтобы направить все запросы `/search` в новый контроллер).
   3.3. Вариант без полного override: оставить стандартный `/search` в качестве «резервного» и при клике «Поиск» перенаправлять пользователя на URL `/search?s=…`, чтобы PrestaShop отработал привычный поиск.

4. **Установка модуля на другой сайт**
   4.1. Упаковка модуля (`sphinxsearch.zip`) с ровно заданным деревом файлов и без лишних вложений.
   4.2. Загрузка и установка через админку PrestaShop.
   4.3. Настройка параметров (host/port/index).
   4.4. Вставка хука `{hook h='displayTop'}` (или `{hook h='displaySearch'}`) в шаблон темы.
   4.5. Проверка работы: Sphinx работает, индекс содержит данные, AJAX-поиск на фронте и при клике «Поиск» идёт перенаправление.

5. **Поддержка и распространение**
   5.1. Документация для покупателя.
   5.2. Примеры возможных ошибок и пути их решения.
   5.3. Настройка cron-задач (для disk-индекса).
   5.4. Инструкции по обновлению (например, переход на Sphinx 4.x, адаптация SQL-запросов и т. п.).

---

## 2. Подготовка сервера: установка и настройка Sphinx/Manticore

> **Цель:** получить работающий демон Sphinx (или Manticore) с индексами товаров PrestaShop, чтобы наши PHP-скрипты могли к нему подключаться через SphinxQL на порту (по умолчанию 9306 для Sphinx, 9308 для Manticore).

### 2.1. Системные требования

* **ОС:** Linux-сервер (Ubuntu 18.04+, Debian 9+, CentOS 7+ или аналогичный вариант с поддержкой apt/yum).
* **SSH-доступ:** чтобы установить/собрать и запускать демона Sphinx.
* **БД PrestaShop:** MySQL/MariaDB 5.7+ (на том же сервере или доступный по сети).
* **PHP:** 7.2+ с расширением `PDO_MYSQL`.
* **PrestaShop:** 1.7.x (минимум 1.7.0.0).
* **Права:** возможность создать каталог для хранения индексов `/var/lib/sphinxsearch` (или другой, указанный в конфигурации).

### 2.2. Установка Sphinx/Manticore

1. **Через пакеты дистрибутива (обычно устаревшая версия, но подходит для базового теста):**

   ```bash
   sudo apt-get update
   sudo apt-get install -y sphinxsearch
   ```

   Если нужна более свежая версия (Sphinx 3.x/4.x) или используется Manticore, скачиваем исходники с официального сайта:

   ```bash
   wget http://sphinxsearch.com/files/sphinx-3.4.1-release.tar.gz
   tar -xzf sphinx-3.4.1-release.tar.gz
   cd sphinx-3.4.1-release
   ./configure --prefix=/usr --sysconfdir=/etc --with-mysql
   make && sudo make install
   ```

   Для Manticore (форк Sphinx) аналогично:

   ```bash
   # Пример для Manticore 3.x
   wget https://repo.manticoresearch.com/manticoresearch-3.4.0-1-linux-amd64.tar.gz
   tar -xzf manticoresearch-3.4.0-1-linux-amd64.tar.gz
   cd manticoresearch-3.4.0-1-linux-amd64
   sudo ./install.sh   # установит бинарники /usr/bin/indexer, /usr/bin/searchd и т. д.
   ```

2. **Проверка установки:**

   ```bash
   which searchd      # например, /usr/bin/searchd
   which indexer      # например, /usr/bin/indexer
   searchd --help     # должен показать справку по Sphinx/Manticore
   ```

3. **Создание каталога для индексов:**

   ```bash
   sudo mkdir -p /var/lib/sphinxsearch/data
   sudo chown -R sphinxsearch:sphinxsearch /var/lib/sphinxsearch
   sudo chmod -R 755 /var/lib/sphinxsearch
   ```

   *(в зависимости от дистрибутива, юзера/группы может быть `sphinxsearch` или `manticore` — убедитесь, что у демона есть права на чтение/запись в этом каталоге).*

### 2.3. Настройка конфигурационного файла `sphinx.conf`

По умолчанию конфиг лежит в `/etc/sphinxsearch/sphinx.conf` (Ubuntu) или `/etc/sphinx/sphinx.conf`. Если вы собирали из исходников, выберите собственный путь, например `/etc/sphinxsearch/sphinx.conf`.

**Примерный рабочий вариант для PrestaShop (Sphinx 4.x):**

```conf
# /etc/sphinxsearch/sphinx.conf

# Источник данных (source) для товаров PrestaShop
source src_products
{
    type          = mysql
    sql_host      = 127.0.0.1
    sql_user      = <DB_USER>
    sql_pass      = <DB_PASS>
    sql_db        = <DB_NAME>
    sql_port      = 3306
    sql_query_pre = SET NAMES utf8
    sql_query     = \
      SELECT p.id_product AS id, \
             p.id_product AS product_id, \
             p.reference      AS reference, \
             pl.name          AS name, \
             m.name           AS manufacturer_name, \
             cl.link_rewrite  AS link_rewrite, \
             pl.link_rewrite  AS product_link_rewrite, \
             (SELECT image_shop.id_image \
              FROM ps_image i \
              JOIN ps_image_shop image_shop \
                ON (i.id_image = image_shop.id_image) \
              WHERE i.id_product = p.id_product \
                AND image_shop.id_shop = 1 \
              LIMIT 1) AS id_image, \
             IFNULL(sa.quantity, 0) AS quantity, \
             CONCAT('https://', SUBSTRING_INDEX(SUBSTRING_INDEX(@HOSTNAME, '/', 3), '/', -1), \
                    '/img/p/', i.id_image, '/small_default/') AS image_url, \
             p.price          AS price \
      FROM ps_product p \
      LEFT JOIN ps_product_lang pl \
        ON (p.id_product = pl.id_product AND pl.id_lang = 1) \
      LEFT JOIN ps_manufacturer m \
        ON (p.id_manufacturer = m.id_manufacturer) \
      LEFT JOIN ps_category_product cp \
        ON (p.id_product = cp.id_product) \
      LEFT JOIN ps_category_lang cl \
        ON (cp.id_category = cl.id_category AND cl.id_lang = 1) \
      LEFT JOIN ps_stock_available sa \
        ON (p.id_product = sa.id_product) \
      WHERE p.active = 1

    sql_attr_uint   = product_id
    sql_attr_uint   = id_image
    sql_attr_uint   = quantity
    sql_attr_float  = price
}

# Описание индекса (disk-index или RT-index)
index products_index
{
    source          = src_products
    path            = /var/lib/sphinxsearch/data/products_index
    # Если хотим RT-индекс (Realtime), меняем на type=rt; но для простоты disk-index + cron подойдёт
    type            = rt
    min_prefix_len  = 1
    enable_star     = 1
    morphology      = stem_en, stem_ru
    html_strip      = 1

    # Поля, которые участвуют в полнотекстовом поиске (через MATCH)
    rt_field        = name
    rt_field        = reference
    rt_field        = manufacturer_name
    rt_field        = link_rewrite
    rt_field        = product_link_rewrite
    rt_field        = image_url

    # Атрибуты для фильтров/сортировки
    sql_attr_uint   = product_id
    sql_attr_uint   = id_image
    sql_attr_uint   = quantity
    sql_attr_float  = price

    # Вес полей для релевантности (можно тонко настраивать)
    rt_field_weight = name=5, reference=3, manufacturer_name=2, link_rewrite=1
}

searchd
{
    listen          = 9306:mysql41
    listen          = 9312
    log             = /var/log/sphinx/searchd.log
    query_log       = /var/log/sphinx/query.log
    read_timeout    = 5
    pid_file        = /var/run/sphinxsearch/searchd.pid
    seamless_rotate = 1
    preopen_indexes = 1
    # Можно задать user = sphinxsearch
}
```

**Обратите внимание:**

* `@HOSTNAME` — переменная, которую нужно задать в `/etc/default/sphinxsearch` (Ubuntu) или в скрипте запуска `searchd`, чтобы в `image_url` корректно собирался домен (например: `export HOSTNAME=vm-65fef869.na4u.ru`).
* `type = rt` позволяет сразу добавлять/обновлять документы через SphinxQL, но тогда нет обычной индексации через `indexer --all`. Для начала достаточно disk-индекса: замените `type = rt` на `type = plain` и выполните:

  ```bash
  sudo -u sphinxsearch indexer --all
  ```

  А затем в cron:

  ```
  */5 * * * * /usr/bin/indexer --all --rotate >> /var/log/sphinx/indexer.log 2>&1
  ```
* Если используете RT-индекс, *всегда* запускайте `searchd` *до* выполнения любых SQL-запросов на добавление записей. Disk-индекс для старта:

  ```bash
  sudo -u sphinxsearch indexer --rotate products_index
  ```

### 2.4. Запуск и проверка Sphinx

1. **Запустить демона:**

   ```bash
   sudo systemctl enable sphinxsearch
   sudo systemctl start sphinxsearch
   # или, если собирали сами:
   searchd --config /etc/sphinxsearch/sphinx.conf
   ```
2. **Проверить, что демон слушает порт 9306:**

   ```bash
   netstat -plnt | grep 9306
   ```
3. **Сделать тестовый запрос через MySQL-клиент:**

   ```bash
   mysql -h127.0.0.1 -P9306 -e "SELECT id, WEIGHT() AS relevance \
     FROM products_index \
     WHERE MATCH('кабель*') \
     LIMIT 10;"
   ```

   Должен вернуться список `id` и `relevance`. Это доказывает, что Sphinx работает и индекс доступен.

---

## 3. Разработка модуля «Sphinx Search» для PrestaShop

> **Цель:** создать полноценный модуль, который позволит интегрировать AJAX-поиск через Sphinx и/или переопределять фронтальный поиск PrestaShop, отдавая результаты из Sphinx.

### 3.1. Структура папок и файлов модуля

В корне проекта создайте папку `modules/sphinxsearch`, внутри — следующую структуру:

```
modules/
└── sphinxsearch/
    ├── config.xml
    ├── config_ru.xml           # (опционально) для русской локализации
    ├── sphinxsearch.php        # главный класс модуля
    ├── src/
    │   └── Service/
    │       └── SphinxClient.php # PHP-клиент для SphinxQL (через PDO)
    ├── controllers/
    │   └── front/
    │       └── ajaxsearch.php   # контроллер, отдающий JSON-результаты
    ├── assets/
    │   ├── css/
    │   │   └── ajax-search.css  # стили для выпадающего списка
    │   └── js/
    │       └── ajax-search.js   # логика AJAX-поиска в браузере
    ├── views/
    │   └── templates/
    │       ├── hook/
    │       │   └── searchbar.tpl # шаблон поля поиска + контейнер для AJAX
    │       └── front/
    │           └── ajax.tpl      # (можно пустым или удалить)
    └── README.md                # подробная документация (можно взять из вашего ReadMe)
```

### 3.2. Файл конфигурации `config.xml` и локализация

**config.xml** (корневая папка модуля) — минимальный пример, который PrestaShop требует для установки:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<module>
  <name>sphinxsearch</name>
  <displayName><![CDATA[Sphinx Search]]></displayName>
  <version>1.0.0</version>
  <author>BelenaWeb</author>
  <tab>front_office_features</tab>
  <is_configurable>1</is_configurable>
  <need_instance>0</need_instance>
  <description><![CDATA[Интеграция быстрого AJAX-поиска на основе Sphinx.]]></description>
</module>
```

Если нужен перевод интерфейса (например, русский), создайте рядом файл `config_ru.xml` с теми же тегами, но обёрнутыми в `<![CDATA[]]>` на русском. Пример:

```xml
<?xml version="1.0" encoding="UTF-8" ?>
<module>
  <name>sphinxsearch</name>
  <displayName><![CDATA[Sphinx Search]]></displayName>
  <version><![CDATA[1.0.0]]></version>
  <description><![CDATA[Модуль быстрого AJAX-поиска на основе Sphinx.]]></description>
  <author><![CDATA[BelenaWeb]]></author>
  <tab><![CDATA[front_office_features]]></tab>
  <is_configurable>1</is_configurable>
  <need_instance>0</need_instance>
</module>
```

### 3.3. Главный класс модуля: `sphinxsearch.php`

Разместите файл `modules/sphinxsearch/sphinxsearch.php`. Он содержит методы установки, удаления, рендеринг формы конфигурации в бэк-офисе и вывод хука (этап `displayTop` или `displaySearch`). Ниже — пошаговый разбор:

```php
<?php
/**
 *  Файл: modules/sphinxsearch/sphinxsearch.php
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class SphinxSearch extends Module
{
    public function __construct()
    {
        $this->name = 'sphinxsearch';
        $this->tab = 'front_office_features';
        $this->version = '1.0.0';
        $this->author = 'BelenaWeb';
        $this->need_instance = 0;
        // Ограничиваем версии PrestaShop (минимум 1.7.0.0)
        $this->ps_versions_compliancy = ['min' => '1.7.0.0', 'max' => _PS_VERSION_];
        $this->bootstrap = true;

        parent::__construct();
        $this->displayName = $this->l('Sphinx Search');
        $this->description = $this->l('Интеграция быстрого AJAX-поиска на основе Sphinx.');
    }

    /**
     * Установка модуля
     */
    public function install()
    {
        // По умолчанию сохраняем настройки подключения к Sphinx
        Configuration::updateValue('SPHINX_HOST', '127.0.0.1');
        Configuration::updateValue('SPHINX_PORT', '9306');
        Configuration::updateValue('SPHINX_INDEX', 'products_index');

        return parent::install()
            && $this->registerHook('displayHeader')   // подключим CSS/JS в шапке
            && $this->registerHook('displayTop')      // выведем поле поиска (searchbar.tpl)
            // хуки событий товара (если захотите RT-индексацию)
            && $this->registerHook('actionProductAdd')
            && $this->registerHook('actionProductUpdate')
            && $this->registerHook('actionProductDelete')
            // если нужно прописать свой маршрут для /search (override)
            && $this->registerHook('moduleRoutes');
    }

    /**
     * Деинсталляция модуля
     */
    public function uninstall()
    {
        Configuration::deleteByName('SPHINX_HOST');
        Configuration::deleteByName('SPHINX_PORT');
        Configuration::deleteByName('SPHINX_INDEX');

        return parent::uninstall();
    }

    /**
     * Отображение формы настроек в Back Office
     */
    public function getContent()
    {
        $output = '';
        if (Tools::isSubmit('submit'.$this->name)) {
            $host  = Tools::getValue('SPHINX_HOST');
            $port  = Tools::getValue('SPHINX_PORT');
            $index = Tools::getValue('SPHINX_INDEX');

            Configuration::updateValue('SPHINX_HOST', $host);
            Configuration::updateValue('SPHINX_PORT', $port);
            Configuration::updateValue('SPHINX_INDEX', $index);

            $output .= $this->displayConfirmation($this->l('Настройки сохранены'));
        }

        return $output . $this->renderForm();
    }

    /**
     * Генерация HelperForm для админ-части (три поля: host, port, index)
     */
    protected function renderForm()
    {
        $default_lang = (int)Configuration::get('PS_LANG_DEFAULT');

        $fields_form = [[
            'form' => [
                'legend' => [
                    'title' => $this->l('Настройки Sphinx Search'),
                    'icon'  => 'icon-cogs',
                ],
                'input' => [
                    [
                        'type'     => 'text',
                        'label'    => $this->l('Sphinx Host'),
                        'name'     => 'SPHINX_HOST',
                        'size'     => 30,
                        'required' => true,
                    ],
                    [
                        'type'     => 'text',
                        'label'    => $this->l('Sphinx Port'),
                        'name'     => 'SPHINX_PORT',
                        'size'     => 6,
                        'required' => true,
                    ],
                    [
                        'type'     => 'text',
                        'label'    => $this->l('Index Name'),
                        'name'     => 'SPHINX_INDEX',
                        'size'     => 30,
                        'required' => true,
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Сохранить'),
                    'class' => 'btn btn-default pull-right',
                ],
            ],
        ]];

        $helper = new HelperForm();
        $helper->show_toolbar   = false;
        $helper->module         = $this;
        $helper->identifier     = $this->identifier;
        $helper->submit_action  = 'submit'.$this->name;
        $helper->currentIndex   = AdminController::$currentIndex.'&configure='.$this->name;
        $helper->token          = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars       = [
            'fields_value' => [
                'SPHINX_HOST'  => Configuration::get('SPHINX_HOST'),
                'SPHINX_PORT'  => Configuration::get('SPHINX_PORT'),
                'SPHINX_INDEX' => Configuration::get('SPHINX_INDEX'),
            ],
            'languages'    => $this->context->controller->getLanguages(),
            'id_language'  => $default_lang,
        ];

        return $helper->generateForm($fields_form);
    }

    /**
     * Хук displayHeader — подключаем CSS/JS на фронте
     */
    public function hookDisplayHeader()
    {
        $this->context->controller->registerJavascript(
            'module-sphinxsearch-js',
            'modules/'.$this->name.'/assets/js/ajax-search.js',
            ['position' => 'bottom', 'priority' => 150]
        );
        $this->context->controller->registerStylesheet(
            'module-sphinxsearch-css',
            'modules/'.$this->name.'/assets/css/ajax-search.css',
            ['media' => 'all', 'priority' => 150]
        );
    }

    /**
     * Хук displayTop — рендерим поле поиска и контейнер для AJAX-результатов
     */
    public function hookDisplayTop($params)
    {
        // URL к AJAX-контроллеру «ajaxsearch»
        $ajaxUrl = $this->context->link->getModuleLink(
            'sphinxsearch',
            'ajaxsearch',
            [],
            true
        );

        $this->context->smarty->assign([
            'ajax_url'      => $ajaxUrl,
            'search_string' => '', // сюда можно передавать значение поля, если хотим его «заполнить»
        ]);

        return $this->display(__FILE__, 'views/templates/hook/searchbar.tpl');
    }

    /**
     * Хуки обновления товара — сюда можно добавить вызовы indexer для disk-индекса
     * или отправку данных в RT-индекс.
     */
    public function hookActionProductAdd($params)
    {
        // TODO: при добавлении товара — вызвать indexer --rotate либо RT-подключение
    }

    public function hookActionProductUpdate($params)
    {
        // TODO: при обновлении товара
    }

    public function hookActionProductDelete($params)
    {
        // TODO: при удалении товара
    }

    /**
     * Опционально: если хотим полностью переопределить /search, можно прописать маршруты
     */
    public function hookModuleRoutes($params)
    {
        return [
            'module-sphinxsearch-search' => [
                'controller'  => 'search',
                'rule'        => 'search',
                'keywords'    => ['s' => ['regexp' => '[^/]+', 'param' => 's']],
                'params'      => [
                    'fc' => 'module',
                    'module' => 'sphinxsearch',
                ],
            ],
        ];
        // Этот маршрут направит все запросы search?s=… к контроллеру sphinxsearch/search
        // Но часто обходятся без этого: просто позволяют форме отправляться на /search,
        // а в шаблоне AJAX-поиск работает «в фоне», а при нажатии Enter/«Поиск» перенаправляют на стандартный /search.
    }
}
```

> **Пояснения ключевых моментов:**
>
> * `hookDisplayHeader`: подключает CSS/JS на любой странице, чтобы поле поиска и результаты корректно отобразились.
> * `hookDisplayTop`: выводит HTML-код поля поиска (`searchbar.tpl`) в начале страницы (обычно в хэдере). Вы можете привязать его к любому другому хуку (например, `displaySearch`), если вам так удобнее.
> * `hookModuleRoutes`: позволяет переопределить URL `/search` (например, чтобы вместо стандартного SearchController используется ваш собственный). Необязательно, если вы хотите оставлять стандартный поиск как fallback.
> * Для RT-индексации в `hookActionProduct*` можно реализовать прямую вставку/обновление через SphinxQL (но к моменту MVP это можно оставить TODO).

### 3.4. Сервисный класс `SphinxClient.php`

Разместите в `modules/sphinxsearch/src/Service/SphinxClient.php`. Этот класс создаёт PDO-соединение к SphinxQL и выполняет запрос вида `SELECT id, WEIGHT() AS relevance ...`. Пример:

```php
<?php
namespace SphinxSearch\Service;

use PDO;
use PDOException;

class SphinxClient
{
    private PDO $pdo;

    /**
     * Формируем DSN вида mysql:host=хост;port=порт;dbname=имя_индекса
     */
    public function __construct(string $host, int $port, string $index)
    {
        $dsn = "mysql:host={$host};port={$port};dbname={$index}";
        try {
            $this->pdo = new PDO($dsn, '', '', [
                PDO::ATTR_ERRMODE          => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            throw new PDOException('SphinxQL connection failed: ' . $e->getMessage());
        }
    }

    /**
     * Выполняет поиск по заданной строке $query, возвращает до $limit записей.
     * Возвращает массив ['id' => int, 'relevance' => int].
     */
    public function search(string $query, int $limit = 10): array
    {
        // Экранируем опасные символы (не даём вставить спецсимволы Sphinx)
        $safe = preg_replace('/[^\p{L}\p{N}\s\-_]/u', ' ', $query);
        $safe = trim(preg_replace('/\s+/', ' ', $safe));
        if ($safe === '') {
            return [];
        }

        // Разбиваем на слова, добавляем wildcard '*'
        $words = preg_split('/\s+/u', $safe);
        $parts = [];
        foreach ($words as $w) {
            if (mb_strlen($w) >= 1) {
                $parts[] = $w . '*';
            }
        }
        if (empty($parts)) {
            return [];
        }

        // Собираем MATCH-выражение
        $matchExpr = implode(' ', $parts);

        $sql = "
            SELECT id, WEIGHT() AS relevance
            FROM products_index
            WHERE MATCH(:match)
            ORDER BY relevance DESC
            LIMIT :limit
        ";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':match', $matchExpr, PDO::PARAM_STR);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("[SphinxClient] Query failed: {$e->getMessage()}");
            return [];
        }
    }
}
```

> **Примечания:**
>
> 1. Мы удаляем все спецсимволы, чтобы предотвратить SphinxQL‐инъекции.
> 2. Веса полей (`weights`) задаются в конфиге `sphinx.conf`, поэтому в PHP-коде мы не указываем дополнительные параметры.
> 3. Используем суффиксный `*`, чтобы поддержать префиксный поиск по каждому слову.

### 3.5. Контроллер AJAX-поиска: `ajaxsearch.php`

Всю логику поиска через Sphinx и выборку данных товаров PrestaShop помещаем в файл `modules/sphinxsearch/controllers/front/ajaxsearch.php`. Этот контроллер при GET-запросе `?q=…` возвращает JSON-массив найденных товаров. Пример:

```php
<?php
/**
 * Файл: modules/sphinxsearch/controllers/front/ajaxsearch.php
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class SphinxSearchAjaxsearchModuleFrontController extends ModuleFrontController
{
    public $ajax = true;

    public function initContent()
    {
        parent::initContent();

        // Получаем строку поиска
        $q = Tools::getValue('q', '');
        if (trim($q) === '') {
            // Пустой запрос — сразу возвращаем пустой массив
            header('Content-Type: application/json; charset=UTF-8');
            die(json_encode(['products' => []]));
        }

        // Подключаем SphinxClient
        require_once $this->module->getLocalPath() . 'src/Service/SphinxClient.php';
        $host  = Configuration::get('SPHINX_HOST');
        $port  = (int)Configuration::get('SPHINX_PORT');
        $index = Configuration::get('SPHINX_INDEX');
        $sphinx = new \SphinxSearch\Service\SphinxClient($host, $port, $index);

        try {
            $hits = $sphinx->search($q, 10);
        } catch (Exception $e) {
            header('Content-Type: application/json; charset=UTF-8');
            die(json_encode(['products' => []]));
        }

        $ids = array_column($hits, 'id');
        $products = [];
        if (!empty($ids)) {
            // Подготавливаем placeholders для SQL IN (?, ?, …)
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $sql = "
                SELECT p.id_product,
                       pl.name,
                       p.reference,
                       m.name AS manufacturer_name,
                       pl.link_rewrite AS product_link_rewrite,
                       i.id_image,
                       sa.quantity,
                       p.price
                FROM " . _DB_PREFIX_ . "product p
                LEFT JOIN " . _DB_PREFIX_ . "product_lang pl
                  ON p.id_product = pl.id_product
                  AND pl.id_lang = " . (int)$this->context->language->id . "
                LEFT JOIN " . _DB_PREFIX_ . "manufacturer m
                  ON p.id_manufacturer = m.id_manufacturer
                LEFT JOIN " . _DB_PREFIX_ . "image i
                  ON (p.id_product = i.id_product AND i.cover = 1)
                LEFT JOIN " . _DB_PREFIX_ . "stock_available sa
                  ON p.id_product = sa.id_product
                WHERE p.active = 1
                  AND p.id_product IN ($placeholders)
            ";

            $products = Db::getInstance()->executeS($sql, $ids);
        }

        // Формируем финальный JSON
        $result = [];
        foreach ($products as $row) {
            $imgUrl = $row['id_image']
                ? $this->context->link->getImageLink(
                    $row['product_link_rewrite'],
                    $row['id_image'],
                    'small_default'
                  )
                : '';
            $result[] = [
                'id_product'        => (int)$row['id_product'],
                'name'              => $row['name'],
                'reference'         => $row['reference'],
                'manufacturer_name' => $row['manufacturer_name'],
                'url'               => $this->context->link->getProductLink($row['id_product']),
                'image'             => $imgUrl,
                'quantity'          => (int)$row['quantity'],
                'availability'      => ((int)$row['quantity'] > 0)
                                       ? $this->l('В наличии')
                                       : $this->l('Под заказ'),
                'price'             => $row['price'],
                'add_to_cart_url'   => $this->context->link->getModuleLink(
                                          $this->module->name,
                                          'ajaxsearch',
                                          ['add' => 1, 'id_product' => $row['id_product'], 'qty' => 1, 'ajax' => 1],
                                          true
                                      ),
            ];
        }

        header('Content-Type: application/json; charset=UTF-8');
        die(json_encode(['products' => $result]));
    }
}
```

> **Особенности:**
>
> * Поле `public $ajax = true;` говорит PrestaShop, что это AJAX-контроллер.
> * Возвращается JSON в формате `{ products: [ … ] }`.
> * Для каждого товара мы добавляем поля: `id_product`, `name`, `reference`, `manufacturer_name`, `url`, `image`, `quantity`, `availability`, `price` и URL для «добавить в корзину».
> * В коде предусмотрен `add_to_cart_url`, но в упрощённом примере он не вызывается (можно расширить, чтобы обрабатывать `?add=1&id_product=…` и сразу добавлять в корзину через AJAX).

### 3.6. Шаблон поиска: `searchbar.tpl`

Файл: `modules/sphinxsearch/views/templates/hook/searchbar.tpl`

```smarty
{*
  Файл: modules/sphinxsearch/views/templates/hook/searchbar.tpl
*}
<div id="search_widget"
     data-search-controller-url="{$ajax_url|escape:'html':'UTF-8'}">
  <form
    method="get"
    action="{$link->getPageLink('search')|escape:'html':'UTF-8'}"
    class="search_story"
    onsubmit="return false;"
  >
    <div class="search_story__input">
      <div class="icon">
        <svg width="100%" height="100%" viewBox="0 0 20 20" fill="none"
             xmlns="http://www.w3.org/2000/svg">
          <path d="M12.7083 8.5445e-07C11.3837 -0.000659413 10.0871 0.381355 8.97448 1.1001C7.86183 1.81885 6.9805 2.84372 6.43648 4.05146C5.89247 5.25921 5.70894 6.59839 5.90796 7.90797C6.10698 9.21754 6.68009 10.4417 7.55834 11.4333L0.833344 19.0667L1.76668 19.9L8.47501 12.3C9.3379 12.975 10.3496 13.434 11.4258 13.6388C12.502 13.8436 13.6115 13.7883 14.662 13.4775C15.7125 13.1667 16.6735 12.6094 17.465 11.8519C18.2565 11.0945 18.8556 10.159 19.2123 9.12318C19.5691 8.08738 19.6731 6.98134 19.5159 5.89717C19.3586 4.81301 18.9446 3.78212 18.3083 2.89036C17.672 1.9986 16.8318 1.2718 15.8577 0.770487C14.8836 0.269175 13.8039 0.00786925 12.7083 0.00833419V8.5445e-07ZM12.7083 12.5C11.2165 12.5 9.78576 11.9074 8.73087 10.8525C7.67598 9.79759 7.08334 8.36684 7.08334 6.875C7.08334 5.38316 7.67598 3.95242 8.73087 2.89753C9.78576 1.84263 11.2165 1.25 12.7083 1.25C14.2002 1.25 15.6309 1.84263 16.6858 2.89753C17.7407 3.95242 18.3333 5.38316 18.3333 6.875C18.3333 8.36684 17.7407 9.79759 16.6858 10.8525C15.6309 11.9074 14.2002 12.5 12.7083 12.5Z"
                fill="rgba(16,16,16,.35)"/>
        </svg>
      </div>

      <input
        id="search_query_top"
        name="s"
        type="text"
        value="{$search_string|default:''}"
        placeholder="{l s='Начните вводить название, например: «кабель двудольный»' d='Shop.Theme.Catalog'}"
        aria-label="{l s='Search' d='Shop.Theme.Catalog'}"
        class="field"
        autocomplete="off"
      />
    </div>

    {** Контейнер для AJAX-результатов **}
    <div id="ajax-search-results" class="ajax-search-dropdown" style="display: none;"></div>

    {** Кнопка «Поиск» **}
    <button id="search_submit_btn" class="btn-gray" type="submit">
      {l s='Поиск' d='Shop.Theme.Catalog'}
    </button>
  </form>
</div>
```

> **Пояснения:**
>
> 1. Поле `<form method="get" action="{$link->getPageLink('search')}">` позволяет по нажатию «Enter» или клику на кнопку «Поиск» отправлять пользователя на стандартный URL `/search?s=…`.
> 2. `onsubmit="return false;"` запрещает отправку формы через Enter, чтобы мы могли ловить Enter в JS и либо делать AJAX-поиск, либо просто разрешать Submit.
> 3. Контейнер `#ajax-search-results` скрыт по умолчанию (стиль `display: none;` в CSS).
> 4. При вводе текста JS-код из `ajax-search.js` подставляет параметры `q=…` к URL модуля (`data-search-controller-url`) и запрашивает JSON.

### 3.7. CSS для AJAX-выпадающего списка: `ajax-search.css`

Файл: `modules/sphinxsearch/assets/css/ajax-search.css`

```css
#ajax-search-results {
  position: absolute;
  top: 100%;
  left: 0;
  right: 0;
  background: #fff;
  border: 1px solid #ccc;
  z-index: 999;
  display: none; /* по умолчанию скрыт */
  max-height: 400px;
  overflow-y: auto;
}

/* Стили для каждого элемента списка */
#ajax-search-results .item {
  display: flex;
  align-items: center;
  padding: 10px;
  border-bottom: 1px solid #eee;
  justify-content: space-between;
}

#ajax-search-results .item__picture img {
  width: 56px;
  height: 56px;
  object-fit: cover;
}

#ajax-search-results .item__header {
  flex: 1;
  margin-left: 10px;
  color: #101010;
  text-decoration: none;
}

#ajax-search-results .item__header .d_title {
  font-size: 14px;
  color: #101010;
}

#ajax-search-results .d_label {
  font-size: 12px;
  color: #666;
}

#ajax-search-results .item__sm .control_cart {
  display: flex;
  align-items: center;
}

#ajax-search-results .item__sm .btn-main {
  margin-right: 8px;
  background-color: #0088cc;
  color: #fff;
  padding: 4px 8px;
  border-radius: 4px;
  font-size: 12px;
}

#ajax-search-results .status-success {
  color: #28a745; /* зелёный для «в наличии» */
  font-size: 12px;
  margin-left: 6px;
}

#ajax-search-results .status-error {
  color: #dc3545; /* красный для «под заказ» */
  font-size: 12px;
  margin-left: 6px;
}

#ajax-search-results .item__price {
  margin-left: 20px;
}

#ajax-search-results .item__price .price__default {
  font-weight: bold;
  font-size: 14px;
}

#ajax-search-results .item__buy .control_cart {
  display: flex;
  align-items: center;
}

#ajax-search-results .item__buy .btn-main {
  color: #fff;
}

#ajax-search-results .item__buy .status-success,
#ajax-search-results .item__buy .status-error {
  font-size: 12px;
}

/* Убираем разделитель у последнего элемента */
#ajax-search-results .item:last-child {
  border-bottom: none;
}
```

### 3.8. JavaScript для AJAX-поиска: `ajax-search.js`

Файл: `modules/sphinxsearch/assets/js/ajax-search.js`

```js
/* Файл: modules/sphinxsearch/assets/js/ajax-search.js */
document.addEventListener('DOMContentLoaded', () => {
  const widget  = document.getElementById('search_widget');
  if (!widget) return;

  /* ─────────────────────────── базовые узлы ─────────────────────────── */
  const ajaxUrl  = widget.dataset.searchControllerUrl;
  const input    = widget.querySelector('#search_query_top');
  const results  = widget.querySelector('#ajax-search-results');
  // const submit   = widget.querySelector('#search_submit_btn'); // больше не нужен

  /* ─────────────────────────── helpers ─────────────────────────── */
  const debounce = (fn, wait = 300) => {
    let t; 
    return (...a) => { 
      clearTimeout(t); 
      t = setTimeout(() => fn(...a), wait); 
    };
  };

  const clearResults = () => {
    if (!results) return;
    results.innerHTML     = '';
    results.style.display = 'none';
  };

  /* ─────────────────────────── рендер результатов ─────────────────────────── */
  const render = ({ products = [] }) => {
    if (!results) return;
    results.innerHTML = '';

    if (!products.length) { 
      clearResults(); 
      return; 
    }

    products.forEach(p => {
      /* ---------- подготовка данных ---------- */
      const brandHL  = (p.manufacturer_name || '').replace(/(Кабель)$/, '<strong>$1</strong>');
      const title    = `${p.name} | ${p.reference} | ${brandHL}`;
      const url      = (() => { 
        try { 
          return new URL(p.url).pathname; 
        } catch { 
          return p.url; 
        } 
      })();
      const inStock  = p.quantity > 0;
      const statCls  = inStock ? 'status-success' : 'status-error';
      const statTxt  = inStock ? 'В наличии'      : 'Под заказ';
      const imgTag   = p.image
        ? `<img src="${p.image}" alt="${p.name}">`
        : `<img class="empty-img" src="/img/p/ru-default-small_default.svg" alt="image">`;
      const priceStr = Number(p.price).toLocaleString('ru-RU', {
        style    : 'currency',
        currency : prestashop.currency.iso_code,
      });

      /* ---------- html одного результата ---------- */
      const el = document.createElement('div');
      el.className = 'item';
      el.innerHTML = `
        <a href="${url}" class="item__picture">${imgTag}</a>

        <a href="${url}" class="item__header">
          <span class="d_title js--search-text">${title}</span>
          <span class="d_label">Код производителя: <span>${p.reference}</span></span>
        </a>

        <div class="item__sm">
          <div class="control_cart">
            <span class="btn-main">Купить</span>
            <span class="${statCls}">${statTxt}</span>
          </div>
        </div>

        <div class="item__price">
          <div class="price">
            <div class="price__default">${priceStr}<span>Шт</span></div>
          </div>
        </div>

        <div class="item__buy">
          <div class="control_cart">
            <form action="${prestashop.urls.pages.cart}"
                  method="post"
                  class="add-to-cart-form control__bottom">
              <input type="hidden" name="id_product" value="${p.id_product}">
              <input type="hidden" name="token"       value="${prestashop.static_token}">
              
              <button type="submit"
                      data-button-action="add-to-cart"
                      data-id-product="${p.id_product}"
                      class="btn-main add-to-cart">
                Купить
              </button>
            </form>
            <span class="${statCls}">${statTxt}</span>
          </div>
        </div>
      `;
      results.appendChild(el);
    });

    results.style.display = 'block';
  };

  /* ─────────────────────────── ajax поиск ─────────────────────────── */
  const search = q => {
    if (!q) { 
      clearResults(); 
      return; 
    }

    const sep = ajaxUrl.includes('?') ? '&' : '?';
    fetch(`${ajaxUrl}${sep}q=${encodeURIComponent(q)}`, { credentials:'same-origin' })
      .then(r => { 
        if (!r.ok) throw Error(`HTTP ${r.status}`); 
        return r.json(); 
      })
      .then(render)
      .catch(err => { 
        console.error('Sphinx AJAX error:', err); 
        clearResults(); 
      });
  };

  /* ─────────────────────────── события ─────────────────────────── */
  if (input) {
    // Живой AJAX-поиск при вводе
    input.addEventListener('input', debounce(e => search(e.target.value.trim()), 300));

    // НЕ перехватываем Enter: позволяем форме отправиться на /search
    // input.addEventListener('keydown', e => {
    //   if (e.key === 'Enter') { 
    //     e.preventDefault(); 
    //     search(input.value.trim()); 
    //   }
    // });
  }

  // Кнопка «Поиск» теперь просто отправляет форму по action="/search" (без JS-перехвата)
  // submit?.addEventListener('click', e => { e.preventDefault(); search(input.value.trim()); });

  // Клик вне виджета — скрываем результаты
  document.addEventListener('click', e => { 
    if (!widget.contains(e.target)) clearResults(); 
  });
});
```

> **Что изменилось:**
>
> 1. **Enter** и кнопка «Поиск» больше не перехватываются JS-кодом, а просто отправляют форму на стандартный `/search?s=…`. Это позволяет не ломать привычный механизм PrestaShop.
> 2. AJAX-поиск срабатывает «oninput» с задержкой (debounce).
> 3. При клике вне виджета список результатов скрывается.

---

## 4. Переопределение стандартного поиска (Override)

Существует два подхода:

1. **Не ломать стандартный SearchController, а лишь дополнять AJAX-функциональность.**

   * В шаблоне `searchbar.tpl` мы указываем `action="{$link->getPageLink('search')}"`.
   * При вводе текста появляется AJAX-список через Sphinx, а если пользователь нажал Enter или кнопку «Поиск», форма отправляется на `/search?s=…`, и стандартный SearchController PrestaShop ищет по штатным SQL-запросам (или, если вы хотите, можно внутри override SearchController добавить логику вызова Sphinx).

2. **Полностью переопределить SearchController (override) и выдавать результаты только из Sphinx.**

   * Прописать `override/controllers/front/SearchController.php` с вашим классом.
   * В нём внутри метода `initContent()` делать вызов SphinxClient вместо стандартного SQL.
   * В `config.xml` зарегистрировать `hookModuleRoutes`, чтобы перенаправить `/search`  на ваш контроллер `module/sphinxsearch/search`.
   * Либо можно переписать `/search` через маршрут:

     ```php
     public function hookModuleRoutes($params)
     {
         return [
             'module-sphinxsearch-search' => [
                 'controller'  => 'search',
                 'rule'        => 'search',
                 'keywords'    => ['s' => ['regexp' => '[^/]+', 'param' => 's']],
                 'params'      => [
                     'fc' => 'module',
                     'module' => 'sphinxsearch',
                 ],
             ],
         ];
     }
     ```
   * Тогда URL `/search?s=…` попадёт в контроллер `SphinxSearchSearchModuleFrontController` (файл `controllers/front/search.php` рядом с `ajaxsearch.php`).
   * В таком файле вы дублируете логику `ajaxsearch`, но вместо `q` берёте `s` → выполняете SphinxQL → возвращаете HTML-шаблон (например, `views/templates/front/ajax.tpl`), который будет выводить товары с пагинацией. Это более сложное решение, требующее изучения стандартного `SearchController` PrestaShop.

> **Рекомендуемый вариант на старте:**
> — Не трогать override SearchController. Оставить стандартный поиск (результаты SQL PrestaShop) как fallback. Основной приоритет — AJAX-выпадающий поиск через Sphinx, а при Enter/«Поиск» пользователь отправляется на `/search?s=…`.
> — Если хотите через некоторое время полностью заменить стандартный поиск Sphinx, тогда создайте свой контроллер `controllers/front/search.php` и опишите там метод `initContent()`, копирующий логику `ajaxsearch`, но возвращающий Smarty-шаблон с полным списком найденных товаров и пагинацией.

---

## 5. Установка модуля на другой сайт PrestaShop

> **Цель:** показать, как развернуть готовый ZIP-архив модуля, настроить и интегрировать Sphinx Search на новом магазине.

### 5.1. Упаковка готового модуля

1. Из папки `modules/sphinxsearch` соберите ZIP-архив **`sphinxsearch.zip`**.

   * В корне архива должны быть именно файлы и папки: `config.xml`, `sphinxsearch.php`, `src/`, `controllers/`, `assets/`, `views/`, `README.md` и т.п.
   * Не упаковывайте лишние каталоги (например, не добавляйте один уровень `modules/`).

2. Проверьте структуру архива командой:

   ```bash
   unzip -l sphinxsearch.zip
   ```

   Вы должны увидеть что-то вроде:

   ```
   sphinxsearch/
   sphinxsearch/config.xml
   sphinxsearch/sphinxsearch.php
   sphinxsearch/src/Service/SphinxClient.php
   sphinxsearch/controllers/front/ajaxsearch.php
   sphinxsearch/assets/css/ajax-search.css
   sphinxsearch/assets/js/ajax-search.js
   sphinxsearch/views/templates/hook/searchbar.tpl
   sphinxsearch/README.md
   ```

   Если структура не такая, перестройте архив.

### 5.2. Установка через админку PrestaShop

1. Зайдите в **Back Office → Modules → Module Manager → Upload a module**.
2. Выберите `sphinxsearch.zip` и дождитесь, пока модуль установится.
3. После установки нажмите **Configure**.

   * Введите «Sphinx Host» (обычно `127.0.0.1`).
   * «Sphinx Port» (по умолчанию `9306`).
   * «Index Name» (как в вашем `sphinx.conf`, чаще всего `products_index`).
   * Сохраните.

Если всё прошло успешно, в списке ваших модулей вы увидите «Sphinx Search», он включён и готов к работе.

### 5.3. Настройка темы: вставка хука

1. Откройте файл темы, где хотите видеть поле поиска (обычно это `themes/<your-theme>/templates/_partials/header.tpl` или `layout-both-columns.tpl`).
2. Найдите место, где стояло `{hook h='displayTop'}` или `{hook h='displaySearch'}` (в зависимости от того, как вы регистрировали хук).
3. Если такого нет, вставьте в нужную позицию:

   ```smarty
   {hook h='displayTop'}
   ```

   или

   ```smarty
   {hook h='displaySearch'}
   ```
4. Сохраните изменения и очистите кеш PrestaShop (Back Office → Advanced Parameters → Performance → Clear cache).

### 5.4. Проверка работы AJAX-поиска

1. На фронте вашего сайта откройте любую страницу. Убедитесь, что в хэдере (или там, где вы вставили хук) появилось поле с placeholder «Начните вводить название, например: «кабель двудольный»».
2. Начните набирать любую строку (например, «кабель»). Через \~300 мс должен появиться выпадающий список результатов из Sphinx.
3. Если нажать **Enter** или кнопку «Поиск», форма отправит запрос на `/search?s=<ваша строка>`, и там будет срабатывать стандартный SearchController (или ваш override, если он настроен).
4. Убедитесь, что при вводе текст на кириллице (или латинице) Sphinx ищет корректно (с учётом морфологии stem\_ru, stem\_en).

### 5.5. Настройка периодической индексации (для disk-индекса)

Если вы в конфигурации используете **disk-index** (тип `type = plain`), а не RT, нужно настроить cron:

```bash
# Откройте crontab (под пользователем sphinxsearch или root, но укажите sudo -u sphinxsearch)
sudo crontab -u sphinxsearch -e
```

Добавьте строку:

```
*/5 * * * * /usr/bin/indexer --all --rotate  >> /var/log/sphinx/indexer.log 2>&1
```

Это будет каждые 5 минут обновлять индекс.
Не забудьте создать файл журнала:

```bash
sudo mkdir -p /var/log/sphinx
sudo touch /var/log/sphinx/indexer.log
sudo chown sphinxsearch:sphinxsearch /var/log/sphinx/indexer.log
```

Если используется **RT-индекс**, дополнительная индексация не нужна — данные добавляются «на лету» через запросы SphinxQL (в `hookActionProductAdd` и т. д.). Но тогда необходимо реализовать соответствующую логику, чтобы при добавлении нового товара в PrestaShop сразу отсылать его в RT-индекс (но это уже расширение).

---

## 6. Пошаговый «чек-лист» по созданию и интеграции модуля

Ниже сведен воедино весь процесс от идеи до готового работающего решения.

### Шаг 1. Подготовка сервера

1.1. Убедитесь, что у вас есть SSH-доступ к серверу, установлен Linux (Ubuntu/Debian/CentOS), PHP ≥ 7.2, MySQL 5.7+, PrestaShop 1.7.x.
1.2. Установите Sphinx (или Manticore) через `apt-get install sphinxsearch` или сборкой из исходников.
1.3. Проверьте `which searchd`, `which indexer`.
1.4. Создайте директорию `/var/lib/sphinxsearch/data`, назначьте права пользователю демона (обычно `sphinxsearch` или `manticore`).
1.5. Скопируйте пример конфига `sphinx.conf` в `/etc/sphinxsearch/sphinx.conf`, вставьте свои `sql_host`, `sql_user`, `sql_pass`, `sql_db`, настройте `sql_query` согласно вашим таблицам (префикс `ps_` или другой).
1.6. Запустите `indexer --all --rotate` (для disk-индекса) или просто `indexer --rotate products_index` (для RT).
1.7. Запустите `searchd --config /etc/sphinxsearch/sphinx.conf` или `sudo systemctl start sphinxsearch`.
1.8. Проверьте через `mysql -h127.0.0.1 -P9306 -e "SELECT id, WEIGHT() AS relevance FROM products_index WHERE MATCH('кабель*') LIMIT 10;"`.

### Шаг 2. Структура и разработка модуля

2.1. Создайте папку `modules/sphinxsearch` в корне PrestaShop.
2.2. Настройте `config.xml` и (опционально) `config_ru.xml`.
2.3. Напишите главный файл `sphinxsearch.php`:

* В конструкторе задайте `name`, `tab`, `version`, `author`, `ps_versions_compliancy`.
* В `install()` зарегистрируйте хуки: `displayHeader`, `displayTop`, `actionProductAdd`, `actionProductUpdate`, `actionProductDelete`, `moduleRoutes` (если нужен override `/search`).
* В `uninstall()` удалите параметры через `Configuration::deleteByName()`.
* В `getContent()` и `renderForm()` реализуйте форму настроек (host, port, index).
* В `hookDisplayHeader()` подключите `ajax-search.js` и `ajax-search.css`.
* В `hookDisplayTop()` передайте Smarty-переменные `ajax_url` (URL AJAX-контроллера) и `search_string` для шаблона `searchbar.tpl`.
* (Опционально) В `hookModuleRoutes()` опишите маршрут `/search` → контроллер вашего модуля.

2.4. В `src/Service/SphinxClient.php` реализуйте соединение через PDO:

* DSN: `mysql:host={$host};port={$port};dbname={$index}`.
* `search()` принимает строку, очищает спецсимволы, строит `*`-wildcard, выполняет `SELECT id, WEIGHT() AS relevance FROM products_index WHERE MATCH(:match) ORDER BY relevance DESC LIMIT :limit`.

2.5. В `controllers/front/ajaxsearch.php` напишите контроллер:

* `public $ajax = true;`
* `initContent()`: получаем `q = Tools::getValue('q')`. Если пусто — возвращаем `{ products: [] }`.
* Подключаем `SphinxClient`, выполняем `search($q, 10)`.
* Берём `id` найденных товаров, делаем обычный SQL на PrestaShop, получаем поля `id_product`, `name`, `reference`, `manufacturer_name`, `link_rewrite`, `id_image`, `quantity`, `price`.
* Формируем JSON: `[{ id_product, name, reference, manufacturer_name, url, image, quantity, availability, price, add_to_cart_url }, …]`.
* Возвращаем с `header('Content-Type: application/json')` и `die(json_encode(['products'=>$result]));`.

2.6. В `views/templates/hook/searchbar.tpl` опишите HTML-разметку поля поиска и контейнер для AJAX-результатов:

* `<div id="search_widget" data-search-controller-url="{$ajax_url}">`
* `<form method="get" action="{$link->getPageLink('search')}" onsubmit="return false;">`
* `<input id="search_query_top" name="s" type="text" value="{$search_string}" placeholder="…">`
* `<div id="ajax-search-results" style="display:none"></div>`
* `<button id="search_submit_btn" type="submit">Поиск</button>`

2.7. В `assets/css/ajax-search.css` пропишите стили для `#ajax-search-results` и `.item`, `.item__picture img`, `.item__header`, `.d_label`, `.item__sm`, `.btn-main`, `.status-success`, `.status-error`, `.item__price .price__default`, `.item__buy` и т. д.

2.8. В `assets/js/ajax-search.js` добавьте логику:

* `const ajaxUrl = widget.dataset.searchControllerUrl`
* Дебаунс при вводе: `input.addEventListener('input', debounce(...))`.
* Метод `search(q)`: `fetch(`\${ajaxUrl}?q=…`) → .then(json) → render(json)`.
* Функция `render({products})`: циклом создаёт `<div class="item">…</div>` с вложенными:

  * `<a href="${url}" class="item__picture">${imgTag}</a>`
  * `<a href="${url}" class="item__header"><span class="d_title">${title}</span><span class="d_label">Код производителя: ${reference}</span></a>`
  * `<div class="item__sm"><div class="control_cart"><span class="btn-main">Купить</span><span class="${statCls}">${statTxt}</span></div></div>`
  * `<div class="item__price"><div class="price__default">${priceStr}<span>Шт</span></div></div>`
  * `<div class="item__buy"><div class="control_cart"><form action="${prestashop.urls.pages.cart}" method="post"><input type="hidden" name="id_product" value="${p.id_product}"><input type="hidden" name="token" value="${prestashop.static_token}"><button type="submit" class="btn-main add-to-cart">Купить</button></form><span class="${statCls}">${statTxt}</span></div></div>`.
* При клике вне контейнера скрываем список результатов.

2.9. (Опционально) При добавлении/обновлении/удалении товара (`hookActionProductAdd`, `hookActionProductUpdate`, `hookActionProductDelete`) можно вызывать `indexer --rotate products_index` или вставлять/удалять запись в RT-индекс через SphinxQL (DSN: `mysql:host=...;port=9306;dbname=products_index`).

### Шаг 3. Тестирование и отладка модуля

3.1. Очистите кеш PrestaShop:

* Back Office → Advanced Parameters → Performance → Clear cache.
* Или вручную удалить содержимое папки `/var/cache/prod/*` (для продакшен) и `/var/cache/dev/*` (для dev).

3.2. Перейдите на фронт: убедитесь, что в хэдере есть поле поиска.
3.3. Откройте DevTools → Network: начните вводить «кабель» → должно сработать API `/module/sphinxsearch/ajaxsearch?q=кабель`.
3.4. Проверьте, что из Sphinx возвращаются `id` товаров, а из БД PrestaShop выгружается полная информация.
3.5. Убедитесь, что стили и верстка не ломаются (CSS подключается).
3.6. Нажмите Enter / «Поиск» → перенаправление на `/search?s=<строка>`. Проверьте, что там либо отрабатывает стандартный поиск PrestaShop, либо, если вы сделали override, это вывод вашего шаблона.

### Шаг 4. Переход в продакшен: установка на другой магазин

4.1. Возьмите `sphinxsearch.zip` и загрузите через «Upload a module».
4.2. После инсталляции нажмите «Configure» → укажите `SPHINX_HOST`, `SPHINX_PORT`, `SPHINX_INDEX`.
4.3. Подключите хук в тему:

```smarty
{hook h='displayTop'}
```

или

```smarty
{hook h='displaySearch'}
```

в шаблоне `header.tpl`.
4.4. Запустите Sphinx на продакшен-сервере:

```bash
sudo systemctl start sphinxsearch
sudo -u sphinxsearch indexer --all --rotate
```

убедитесь, что порт 9306 открыт и демоны слушают.
4.5. Если disk-индекс, добавьте cron:

```
*/5 * * * * /usr/bin/indexer --all --rotate >> /var/log/sphinx/indexer.log 2>&1
```

4.6. Проверьте фронт, введите тестовую строку. Убедитесь, что Sphinx выдаёт результаты.
4.7. Тестируйте готовое решение в разных браузерах, с короткими и длинными запросами, латиницей/кириллицей.

---

## 7. Как расширить функциональность (реaltime-индексация и override полного поиска)

1. **RT-индексация (Realtime index)**

   * В `sphinx.conf`: `index products_index { type = rt ... }`.
   * В `hookActionProductAdd($params)` вызывайте метод:

     ```php
     $product = $params['object']; // объект Product
     // Сформируйте массив данных: id, product_id, reference, name, manufacturer_name, link_rewrite, product_link_rewrite, id_image, quantity, image_url, price
     // Затем выполните SphinxQL: INSERT INTO products_index (id, name, reference, …) VALUES (:id, :name, :reference, …)
     ```
   * Для обновления/удаления аналогичные SQL-запросы (REPLACE или DELETE).
   * Пример:

     ```php
     $host  = Configuration::get('SPHINX_HOST');
     $port  = (int)Configuration::get('SPHINX_PORT');
     $index = Configuration::get('SPHINX_INDEX');
     $dsn = "mysql:host={$host};port={$port};dbname={$index}";
     $pdo = new PDO($dsn, '', '');
     $sql = "INSERT INTO products_index (id, name, reference, ...) VALUES (:id, :name, :reference, ...)";
     $stmt = $pdo->prepare($sql);
     $stmt->execute([
         ':id' => $product->id,
         ':name' => pSQL($product->name),
         // и т. д.
     ]);
     ```

2. **Override SearchController**

   * Создайте файл `override/controllers/front/SearchController.php`:

     ```php
     <?php
     class SearchController extends SearchControllerCore
     {
         public function initContent()
         {
             $query = Tools::getValue('s', '');
             if (trim($query) !== '') {
                 // Выполнить поиск через SphinxClient
                 require_once _PS_MODULE_DIR_ . 'sphinxsearch/src/Service/SphinxClient.php';
                 $host  = Configuration::get('SPHINX_HOST');
                 $port  = (int)Configuration::get('SPHINX_PORT');
                 $index = Configuration::get('SPHINX_INDEX');
                 $sphinx = new \SphinxSearch\Service\SphinxClient($host, $port, $index);
                 $hits = $sphinx->search($query, 20);

                 // Дальше берём аналогично ajaxsearch: получаем подробные данные товаров
                 // и присваиваем их в $this->context->smarty->assign([...])
                 // Затем выводим свой шаблон, например: FrontControllerCore::initContent();
                 $products = []; // результат SQL-запроса к БД PrestaShop по массиву $ids
                 $this->context->smarty->assign([
                     'products' => $products,
                     'nbProducts' => count($products),
                     // и т. д.
                 ]);
                 $this->setTemplate('module:sphinxsearch/views/templates/front/ajax.tpl');
             } else {
                 parent::initContent(); // fallback — стандартный поиск
             }
         }
     }
     ```
   * Выполните `php bin/console cache:clear` (PrestaShop 1.7, если используется Symfony-окружение) или вручную очистите кеш.
   * Если не срабатывает override, проверьте, активирован ли «Allow overrides» (в конфиге).

3. **Проверка корректности override**

   * Зайдите в БО → Advanced Parameters → Performance → отключите «Disable all overrides» (если включено).
   * Чистка кеша.
   * Зайдите на `/search?s=<запрос>` и убедитесь, что вызывается ваш новый контроллер, а не стандартный.

---

## 8. Как подключить модуль на стороннем сайте

1. **Предварительные действия на сервере**

   * Настройте Sphinx/Manticore, как описано в разделе 2, создайте `sphinx.conf` с правильными параметрами БД нового сайта.
   * Запустите демона и убедитесь, что индекс создаётся и обновляется.

2. **Копирование кода модуля**

   * Скачайте `sphinxsearch.zip` (готовый архив).
   * Перейдите в админку нового сайта → Modules → Module Manager → Upload a module → выберите `sphinxsearch.zip`.
   * После инсталляции нажмите «Configure» → введите параметры Sphinx (host, port, index).

3. **Настройка темы**

   * Вставьте `{hook h='displayTop'}` (или `{hook h='displaySearch'}`) в шаблон хедера (header.tpl).
   * Очистите кеш после изменения темы.

4. **Настройка крон-задач (для disk-индекса)**

   * Если используете disk-индекс, добавьте cron для `indexer --all --rotate`.
   * Если используете RT, настройте `hookActionProductAdd/Update/Delete`.

5. **Тестирование**

   * Проверьте AJAX: введите несколько символов — появится выпадающий список.
   * Проверьте стандартный поиск: нажмите Enter/кнопку «Поиск» → должны пойти результаты (либо стандартные PrestaShop, либо ваш переопределённый шаблон `/module/sphinxsearch/search`).
   * Тестируйте разные варианты запросов: короткие, длинные, кириллица, латиница.

---

## 9. Советы по отладке и распространению

1. **Отладка ошибок Sphinx**

   * Если при запросе AJAX вы видите `HTTP 500` или пустой JSON, проверьте логи `searchd.log` и `query.log` (`/var/log/sphinx/`).
   * В логах PHP смотрите `logs/` PrestaShop: там может быть сообщение об ошибке при подключении к Sphinx или SQL.

2. **Частые ошибки при установке**

   * **«No template found for …/themes/…/catalog/listing/search.tpl»**: значит в теме нет шаблона `search.tpl`, а SearchController пытается его отрисовать. Либо создайте этот файл (в простом виде), либо сделайте override, чтобы он не требовал свой шаблон.
   * **«Undefined array key '…' in Product.php»**: обычно связано с нестандартной структурой таблиц или отсутствием локали. Убедитесь, что в запросах выборки полей (`id_category_default`, `link_rewrite` и т. д.) используются корректные префиксы и локали (id\_lang).
   * **AJAX не срабатывает**: проверьте, что JS и CSS подключаются (в `network` DevTools), что в DOM есть `id="search_widget"` с `data-search-controller-url`.
   * **Проблемы с CORS/SSL**: если магазин работает по HTTPS, убедитесь, что `ajaxUrl` начинается с `https://…`, а не `http://…`.

3. **Документация и поддержка**

   * Включите `README.md` внутри архива: опишите кратко, как установить Sphinx, где править `sphinx.conf`, как упаковывать модуль, как подключать крон и т. д.
   * В README добавьте раздел «FAQ», куда занесите распространённые ошибки и их решения.
   * Укажите контакты для техпомощи, сроки обновлений.

4. **Распространение на маркетплейсах**

   * Предоставьте скриншоты бэк-офиса (страница настроек модуля), фронт-энд с AJAX-результатами, демонстрацию «добавления в корзину» прямо из выпадающего списка.
   * Добавьте видео (2–3 мин) «установка модуля + демонстрация поиска».
   * Чётко формулируйте системные требования (PrestaShop 1.7, Sphinx >=2.x, PHP >=7.2).
   * Загрузите ZIP на маркетплейс PrestaShop Addons, свой сайт или Github (если хотите давать открытый репозиторий).

---

## 10. Итог

Вы получили подробный план, который включает:

* **Установка и настройка Sphinx/Manticore** на сервере: подготовка окружения, конфигурация файла `sphinx.conf`, запуск демона, первичная индексация и cron.
* **Создание структуры модуля** для PrestaShop: `config.xml`, `sphinxsearch.php`, `SphinxClient.php`, `ajaxsearch.php`, шаблоны, CSS и JS для AJAX-поиска.
* **Реализацию AJAX-поиска** через SphinxQL: класс-клиент на PDO, контроллер, передача JSON-ответа, отрисовка результатов на фронте.
* **Варианты переопределения** стандартного поиска PrestaShop (override SearchController через `hookModuleRoutes` или прямой файл в `override/controllers/front/SearchController.php`).
* **Установку и интеграцию** модуля на другом сайте: упаковка ZIP, загрузка через админку, вставка хука в тему, проверка работы и настройка cron.
* **Советы по тестированию, отладке и распространению** модуля: распространённые ошибки, логирование, полная документация для конечного пользователя.

Следуя этому пошаговому плану, вы сможете без проблем:

1. Настроить Sphinx/Manticore на любом Linux-сервере, чтобы он индексировал товары PrestaShop.
2. Реализовать полноценный модуль, который выдаёт AJAX-результаты поиска через Sphinx.
3. **При необходимости** полностью заменить стандартный поиск PrestaShop собственным контроллером на основе Sphinx.
4. Паковать и устанавливать готовый модуль на другие проекты PrestaShop, минимизируя доработки.
Быстрая проверка аякс выдачи
chmod +x check_sphinx.sh
Запусти:

bash
Копировать код
./check_sphinx.sh
