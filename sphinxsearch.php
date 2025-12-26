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
        $this->ps_versions_compliancy = ['min' => '1.7.0.0', 'max' => _PS_VERSION_];
        $this->bootstrap = true;

        parent::__construct();
        $this->displayName = $this->l('Sphinx Search');
        $this->description = $this->l('Интеграция быстрого AJAX-поиска на основе Sphinx.');
    }

    public function install()
    {
        // Значения по умолчанию (настройки Sphinx)
        Configuration::updateValue('SPHINX_HOST', '127.0.0.1');
        Configuration::updateValue('SPHINX_PORT', '9306');
        Configuration::updateValue('SPHINX_INDEX', 'products_index');

        return parent::install()
            && $this->registerHook('displayHeader')     // подключаем JS и CSS
            && $this->registerHook('displayTop')        // выводим поле поиска в шапке
            && $this->registerHook('actionProductAdd')  // (опционально) для обновления RT-индекса
            && $this->registerHook('actionProductUpdate')
            && $this->registerHook('actionProductDelete');
            
    }

    public function uninstall()
    {
        // Удаляем настройки
        Configuration::deleteByName('SPHINX_HOST');
        Configuration::deleteByName('SPHINX_PORT');
        Configuration::deleteByName('SPHINX_INDEX');

        return parent::uninstall();
    }

    /**
     * Отображение формы настроек в Back Office.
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
     * Собираем HelperForm для админ-конфигурации (три поля: host, port, index).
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
     * Хук displayHeader — подключаем JS и CSS.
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
     * Хук displayTop — рендерим поле поиска (searchbar.tpl).
     * Здесь мы передаём:
     *   - ajax_url   для AJAX-подсказок
     *   - search_string текущее значение (пока пусто)
     *   - search_link  URL стандартной страницы /search
     */
    public function hookDisplayTop($params)
    {
        // 1) Формируем URL к AJAX-контроллеру «ajaxsearch»
        $ajaxUrl = $this->context->link->getModuleLink(
            $this->name,
            'ajaxsearch',
            [],
            true
        );

        // 2) Формируем URL обычного поиска: /index.php?controller=search
        $searchLink = $this->context->link->getPageLink('search', true);

        // 3) Передаём параметры в шаблон
        $this->context->smarty->assign([
            'ajax_url'      => $ajaxUrl,
            'search_string' => '',            // пустое значение по умолчанию
            'search_link'   => $searchLink,   // URL для отправки формы «Поиск»
        ]);

        return $this->display(__FILE__, 'views/templates/hook/searchbar.tpl');
    }

    /**
     * Хуки обновления товара — сюда можно добавить вызов indexer или RT-индексацию.
     */
    public function hookActionProductAdd($params)
    {
        // TODO: при добавлении товара — вызвать indexer --rotate либо RT-добавление
    }

    public function hookActionProductUpdate($params)
    {
        // TODO: при обновлении товара
    }

    public function hookActionProductDelete($params)
    {
        // TODO: при удалении товара
    }
}
