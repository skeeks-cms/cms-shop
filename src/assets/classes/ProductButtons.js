/*
 * Кнопки товара в блоках сайта: {% cart_button item %}, {% favorite_button item %}, {% compare_button item %}.
 * Запросы — прежние, через sx.Shop, поэтому счётчики шапки, корзина и аналитика работают сами. Отметка меняется только по ответу сервера и сразу
 * у всех кнопок этого товара: в блоках и в штатных карточках. Обработчики штатных карточек не трогаются.
 */
(function (sx, $) {
    if (sx.productButtons) { return; }
    var kinds = {
        favorite: { add: 'createAjaxFavoriteAddProduct', remove: 'createAjaxFavoriteRemoveProduct', events: 'favoriteAddProduct favoriteRemoveProduct', added: 'favoriteAddProduct', wrapper: '.sx-favorite-product', trigger: '.sx-favorite-product-trigger' },
        compare: { add: 'createAjaxCompareAddProduct', remove: 'createAjaxCompareRemoveProduct', events: 'compareAddProduct compareRemoveProduct', added: 'compareAddProduct', wrapper: '.sx-compire-product', trigger: '.sx-compire-product-trigger' }
    };
    var busy = {}; // вид и товар, на который ещё не ответил сервер

    function buttons(kind, id) {
        return $('[data-sx-element="' + kind + '"][data-id="' + Number(id) + '"]');
    }
    function say(text) {
        var box = $('.sx-product-buttons-status');
        if (!box.length) { box = $('<div class="sx-product-buttons-status" role="status" aria-live="polite"></div>').appendTo('body'); }
        box.text(''); setTimeout(function () { box.text(text); }, 50);
    }
    function wait(kind, id, isBusy) {
        busy[kind + id] = isBusy;
        buttons(kind, id).toggleClass('is-busy', isBusy).attr('aria-busy', isBusy ? 'true' : null);
    }
    function paint(kind, id, isOn) {
        buttons(kind, id).each(function () {
            var button = $(this).toggleClass('is-active', isOn).attr('aria-pressed', isOn ? 'true' : 'false');
            var next = button.attr(isOn ? 'data-label-on' : 'data-label');
            if (next === undefined) { return; }
            var label = button.find('.sx-button-label'), was = label.text();
            label.text(next);
            var full = button.attr('aria-label') || '';
            if (was && next && full.indexOf(was + ': ') === 0) { button.attr('aria-label', next + full.slice(was.length)); }
        });
        // Штатные карточки того же товара; нажатую меняет ещё и её собственный обработчик, на то же самое.
        $(kinds[kind].wrapper).filter(function () { return Number($(this).data('product_id')) === Number(id); }).each(function () {
            var wrapper = $(this);
            if (Boolean(Number(wrapper.data('is-added'))) === isOn) { return; }
            wrapper.data('is-added', isOn ? 1 : 0).find(kinds[kind].trigger).empty().append($('<i>').addClass(String(wrapper.data(isOn ? 'added-icon-class' : 'not-added-icon-class') || '')));
        });
    }
    /** Свои обработчики — настройками запроса: их jQuery вызывает первыми, и сбой чужого обработчика кнопку не заморозит. */
    function send(query, kind, id, success) {
        wait(kind, id, true);
        query.set('timeout', 20000);
        query.set('success', function (answer) {
            wait(kind, id, false);
            if (!success(answer || {})) { say((answer && answer.message) || 'Не получилось. Обновите страницу и попробуйте ещё раз'); }
        });
        query.set('error', function () {
            wait(kind, id, false);
            say('Нет связи с сайтом, ничего не изменилось. Попробуйте ещё раз');
        });
        query.execute();
    }
    function press(button) {
        var kind = button.attr('data-sx-element'), id = Number(button.attr('data-id'));
        if (!sx.Shop || !id) { return false; }
        if (busy[kind + id]) { return true; }
        if (kind === 'cart') {
            send(sx.Shop.createAjaxAddProduct(id, 1), kind, id, function (answer) {
                if (!answer.success) { return false; }
                buttons(kind, id).addClass('is-added');
                say(answer.message);
                return true;
            });
        } else if (kinds[kind]) {
            var isOn = button.attr('aria-pressed') !== 'true';
            send(sx.Shop[isOn ? kinds[kind].add : kinds[kind].remove](id), kind, id, function (answer) {
                if (!answer.data || answer.data.total === undefined) { return false; }
                paint(kind, id, isOn);
                return true;
            });
        }
        return true;
    }

    // Захват на документе: обработчик автора на карточке-ссылке не уведёт со страницы раньше кнопки.
    document.addEventListener('click', function (event) {
        var button = event.target.closest && event.target.closest('[data-sx-element]');
        if (!button || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) { return; }
        if (press($(button))) { event.preventDefault(); event.stopPropagation(); }
    }, true);
    document.addEventListener('keydown', function (event) {
        var target = event.target;
        // Ссылка корзины со скриптом — кнопка: её нажимают и пробелом.
        if (event.key === ' ' && target.matches && target.matches('a[data-sx-element]')) { event.preventDefault(); target.click(); }
    });

    function roles() { $('a[data-sx-element="cart"]').attr('role', 'button'); }
    function covers() { $('[data-sx-closed] .sx-adult-block-text').attr({ role: 'button', tabindex: 0 }); }
    $(function () {
        roles(); covers();
        $(document).on('pjax:complete ajaxComplete', function () { roles(); covers(); });
        $.each(sx.Shop ? kinds : {}, function (kind, about) {
            sx.Shop.on(about.events, function (event, data) {
                if (data.result && data.result.total !== undefined) { paint(kind, data.product_id, event.type === about.added); }
            });
        });
    });

    // Окно возраста — штатное. Фото закрытых товаров на страницу не попали, поэтому после согласия она открывается заново.
    $(document).on('keydown', '[data-sx-closed] .sx-adult-block-text', function (event) {
        if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); $(this).click(); }
    });
    // Блок стоит в своей шапке или подвале, и окна на странице нет: согласие спросит страница товара. Перехват — штатный обработчик событие останавливает.
    document.addEventListener('click', function (event) {
        var cover = event.target.closest && event.target.closest('[data-sx-closed] .sx-adult-block');
        var link = cover && !document.getElementById('sx-adult-modal') && cover.closest('[data-sx-closed]').querySelector('a[href]');
        if (link) { window.location.href = link.href; }
    }, true);
    $(document).on('ajaxSuccess', function (event, xhr, settings) {
        if (typeof settings.data === 'string' && /(^|&)is_allow=/.test(settings.data) && $('[data-sx-closed]').length) { window.location.reload(); }
    });

    sx.productButtons = { press: function (element) { return press($(element)); } };
})(sx, sx.$);
