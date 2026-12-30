/*
 * Числа в готовых частях шапки и подвала: {% part "cart" %}, {% part "favorites" %}, {% part "compare" %}.
 * Меняются только по ответу сервера — из событий sx.Shop — и сразу во всех копиях на странице. Штатную шапку обновляют прежние скрипты, сюда они не смотрят.
 */
(function (sx, $) {
    if (sx.shopHeaderParts) { return; }

    function paint(name, count, total) {
        count = Number(count) || 0;
        // Как на сервере: полметра ткани — тоже товар.
        count = count > 0 ? Math.max(1, Math.floor(count)) : 0;
        $('[data-sx-part="' + name + '"]').each(function () {
            var part = $(this).toggleClass('is-filled', count > 0), sum = part.children('.sx-part-' + name + '__total');
            var text = sum.length && count && total ? total : '';
            part.children('.sx-part-' + name + '__count').text(count).prop('hidden', !count);
            sum.text(text).prop('hidden', !text);
            part.attr('aria-label', part.attr('data-label') + (count ? ': ' + count : '') + (text ? ', ' + text : ''));
        });
    }
    /** Сумма приходит с разметкой знака валюты: в текст идёт то, что видит покупатель. */
    function plain(html) { return $('<div>').html(html || '').text(); }

    function cart() {
        var data = sx.Shop.get('cartData');
        if (data && data.quantity !== undefined) { paint('cart', data.quantity, data.money && Number(data.money.amount) > 0 ? plain(data.money.convertAndFormat) : ''); }
    }

    $(function () {
        if (!sx.Shop) { return; }
        sx.Shop.on('change', cart);
        $.each({ favorites: 'favoriteAddProduct favoriteRemoveProduct', compare: 'compareAddProduct compareRemoveProduct' }, function (name, events) {
            sx.Shop.on(events, function (event, data) {
                if (data.result && data.result.total !== undefined) { paint(name, data.result.total); }
            });
        });
    });

    sx.shopHeaderParts = { paint: paint };
})(sx, sx.$);
