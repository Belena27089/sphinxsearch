{*
  Файл: modules/sphinxsearch/views/templates/hook/searchbar.tpl
*}

<div id="search_widget"
     data-search-controller-url="{$ajax_url|escape:'html':'UTF-8'}">
  <form
    method="get"
    action="{$search_link|escape:'html':'UTF-8'}"
    class="search_story"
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

      {** Контейнер для AJAX-результатов **}
      <div id="ajax-search-results" class="ajax-search-dropdown" style="display: none;"></div>
    </div>

    {** Кнопка «Поиск» **}
    <button id="search_submit_btn" class="btn-gray" type="submit">
      {l s='Поиск' d='Shop.Theme.Catalog'}
    </button>
  </form> 
</div>
