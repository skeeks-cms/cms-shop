/*!
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 03.04.2015
 */
(function (sx, $, _) {
    sx.createNamespace('classes.shop', sx);

    /**
     * @events:
     *
     * viewProduct
     *
     * beforeAddProduct
     * addProduct
     * 
     * beforeAddProducts
     * addProducts
     *
     * beforeRemoveBasket
     * removeBasket
     *
     * beforeUpdateBasket
     * updateBasket
     *
     * breforeAddDiscountCoupon
     * addDiscountCoupon
     *
     * breforeRemoveDiscountCoupon
     * removeDiscountCoupon
     *
     * change
     *
     *
     * detail просмотр страницы товара
     * add товар добавлен в корзину
     * remove товар удален из корзины
     * purchase покупка товаров (data.order, data.products)
     *
     *
     */
    sx.classes.shop._App = sx.classes.Component.extend({

        _init: function () {
            var self = this;
            this.carts = [];

            this.bind('removeBasket addProduct addProducts updateBasket clearCart addDiscountCoupon removeDiscountCoupon updateOrder', function (e, data) {
                self.trigger('change', {
                    'Shop': self
                });
            });
        },

        _onDomReady: function () {
            var self = this;

            //Глобальное место со всем избранным
            self.on("favoriteAddProduct favoriteRemoveProduct", function (e, data) {
                var total = Number(data.result.total);
                var jFavoriteProducts = $(".sx-favorite-products");
                var jTotalWrapper = $(".sx-favorite-total-wrapper", jFavoriteProducts);
                var jTotal = $(".sx-favorite-total", jFavoriteProducts);
                jTotal.empty().append(total);
                if (total > 0) {
                    jTotalWrapper.show();
                } else {
                    jTotalWrapper.hide();
                }

                jFavoriteProducts.animate({
                    transform: 'scale(1.3)'
                }, 200, function () {
                    $(this).animate({
                        transform: 'scale(1)'
                    }, 200, function () {
                        $(this).removeAttr('style');
                    });
                });

            });

            //Глобальное место со всем избранным
            self.on("compareAddProduct compareRemoveProduct", function (e, data) {
                var total = Number(data.result.total);
                var jFavoriteProducts = $(".sx-compare-products");
                var jTotalWrapper = $(".sx-compare-total-wrapper", jFavoriteProducts);
                var jTotal = $(".sx-compare-total", jFavoriteProducts);
                jTotal.empty().append(total);
                if (total > 0) {
                    jTotalWrapper.show();
                } else {
                    jTotalWrapper.hide();
                }

                jFavoriteProducts.animate({
                    transform: 'scale(1.3)'
                }, 200, function () {
                    $(this).animate({
                        transform: 'scale(1)'
                    }, 200, function () {
                        $(this).removeAttr('style');
                    });
                });

            });

            //Клик по добавлению и удаления избранного
            $("body").on("click", ".sx-favorite-product-trigger", function () {

                var jTrigger = $(this);
                var jWrapper = $(this).closest('.sx-favorite-product');
                var isAdded = jWrapper.data("is-added");
                var addedIcon = jWrapper.data("added-icon-class");
                var notAddedIcon = jWrapper.data("not-added-icon-class");
                var product_id = jWrapper.data("product_id");

                if (isAdded) {
                    //remove
                    //add
                    var ajax = self.createAjaxFavoriteRemoveProduct(product_id);
                    ajax.on("success", function (e, data) {
                        jWrapper.trigger("complite", data.response.data);
                        jWrapper.trigger("removed", data.response.data);

                        jWrapper.data("is-added", 0);
                        jTrigger.empty().append(
                            "<i class='" + notAddedIcon + "'></i>"
                        );
                    });
                    ajax.execute();

                } else {
                    //add
                    var ajax = self.createAjaxFavoriteAddProduct(product_id);
                    ajax.on("success", function (e, data) {
                        jWrapper.trigger("complite", data.response.data);
                        jWrapper.trigger("added", data.response.data);

                        jWrapper.data("is-added", 1);
                        jTrigger.empty().append(
                            "<i class='" + addedIcon + "'></i>"
                        );
                    });
                    ajax.execute();
                }
                return false;
            });

            //Клик по добавлению и удаления избранного
            $("body").on("click", ".sx-compire-product-trigger", function () {

                var jTrigger = $(this);
                var jWrapper = $(this).closest('.sx-compire-product');
                var isAdded = jWrapper.data("is-added");
                var addedIcon = jWrapper.data("added-icon-class");
                var notAddedIcon = jWrapper.data("not-added-icon-class");
                var product_id = jWrapper.data("product_id");

                if (isAdded) {
                    //remove
                    //add
                    var ajax = self.createAjaxCompareRemoveProduct(product_id);
                    ajax.on("success", function (e, data) {
                        jWrapper.trigger("complite", data.response.data);
                        jWrapper.trigger("removed", data.response.data);

                        jWrapper.data("is-added", 0);
                        jTrigger.empty().append(
                            "<i class='" + notAddedIcon + "'></i>"
                        );
                    });
                    ajax.execute();

                } else {
                    //add
                    var ajax = self.createAjaxCompareAddProduct(product_id);
                    ajax.on("success", function (e, data) {
                        jWrapper.trigger("complite", data.response.data);
                        jWrapper.trigger("added", data.response.data);

                        jWrapper.data("is-added", 1);
                        jTrigger.empty().append(
                            "<i class='" + addedIcon + "'></i>"
                        );
                    });
                    ajax.execute();
                }
                return false;
            });
        },

        /**
         * Сервер отказал: покупатель видит причину, событий добавления нет. Событие addRefused — теме: закрыть открытую заранее корзину.
         *
         * @param response
         * @returns {boolean}
         */
        _isCartRefused: function (response) {
            if (response && response.success) {
                return false;
            }
            var message = (response && response.message) || 'Не удалось добавить товар в корзину';
            if (sx.notify && sx.notify.error) {
                sx.notify.error(message);
            } else {
                window.alert($('<div>').html(message).text());
            }
            this.trigger('addRefused', {'message': message});
            return true;
        },

        /**
         * @returns {sx.classes.AjaxQuery}
         */
        ajaxQuery: function () {
            return sx.ajax.preparePostQuery('/');
        },

        /**
         * @param Cart
         */
        registerCart: function (Cart) {
            if (!Cart instanceof sx.classes.shop._Cart) {
                throw new Error("Cart object must be instanceof sx.classes.shop._Cart");
            }

            this.carts.push(Cart);
        },


        /**
         * Apply a coupon to order
         *
         * @param coupon_code
         * @returns {sx.classes.shop._App}
         */
        addDiscountCoupon: function (coupon_code) {
            this.createAjaxAddDiscountCoupon().execute();
            return this;
        },

        /**
         * Apply a coupon to order
         *
         * @param coupon_code
         * @returns {*|sx.classes.AjaxQuery}
         */
        createAjaxAddDiscountCoupon: function (coupon_code) {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-add-discount-coupon'));

            ajax.setData({
                'coupon_code': coupon_code,
            });

            ajax.onBeforeSend(function (e, data) {
                self.trigger('beforeAddDiscountCoupon', {
                    'coupon_code': coupon_code,
                });
            });

            ajax.onSuccess(function (e, data) {
                self.set('cartData', data.response.data);

                self.trigger('addDiscountCoupon', {
                    'coupon_code': coupon_code,
                    'response': data.response,
                });
            });

            return ajax;
        },

        createAjaxBuyOneClick: function (product_id, quantity, phone) {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-buy-one-click'));

            product_id = Number(product_id);
            quantity = Number(quantity);

            if (quantity <= 0) {
                quantity = 1;
            }

            ajax.setData({
                'product_id': product_id,
                'quantity': quantity,
                'phone': phone
            });

            ajax.onBeforeSend(function () {
                self.trigger('beforeBuyOneClick', {
                    'product_id': product_id,
                    'quantity': quantity,
                    'phone': phone
                });
            });

            ajax.onSuccess(function (e, data) {
                self.trigger('buyOneClick', {
                    'product_id': product_id,
                    'quantity': quantity,
                    'phone': phone,
                    'response': data.response
                });

                //Если сервер вернул переход на страницу заказа, покупку отправит она (один источник purchase)
                if (data.response.data && data.response.data.product && !data.response.redirect) {
                    self.trigger('purchase', {
                        'order': data.response.data.order,
                        'products': [data.response.data.product]
                    });
                }
            });

            return ajax;
        },


        /**
         * Remove coupon to order
         *
         * @param coupon_code
         * @returns {sx.classes.shop._App}
         */
        removeDiscountCoupon: function (coupon_id) {
            this.createAjaxRemoveDiscountCoupon(coupon_id).execute();
            return this;
        },

        /**
         * Remove coupon to order
         *
         * @param coupon_code
         * @returns {*|sx.classes.AjaxQuery}
         */
        createAjaxRemoveDiscountCoupon: function (coupon_id) {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-remove-discount-coupon'));

            ajax.setData({
                'coupon_id': coupon_id,
            });

            ajax.onBeforeSend(function (e, data) {
                self.trigger('beforeRemoveDiscountCoupon', {
                    'coupon_id': coupon_id,
                });
            });

            ajax.onSuccess(function (e, data) {
                self.set('cartData', data.response.data);

                self.trigger('removeDiscountCoupon', {
                    'coupon_id': coupon_id,
                    'response': data.response,
                });
            });

            return ajax;
        },


        /**
         * Adding product to cart
         *
         * @param product_id
         * @param quantity
         * @param additional
         * @returns {*|sx.classes.AjaxQuery}
         */
        createAjaxAddProduct: function (product_id, quantity, additional) {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-add-product'));

            additional = additional || {};
            quantity = quantity || 0;

            product_id = Number(product_id);
            quantity = Number(quantity);

            if (quantity <= 0) {
                quantity = 1;
            }


            ajax.setData({
                'product_id': product_id,
                'quantity': quantity,
                'additional': additional,
            });

            ajax.onBeforeSend(function (e, data) {
                self.trigger('beforeAddProduct', {
                    'product_id': product_id,
                    'quantity': quantity,
                });
            });

            ajax.onSuccess(function (e, data) {
                if (self._isCartRefused(data.response)) {
                    return;
                }
                self.set('cartData', data.response.data);

                self.trigger('addProduct', {
                    'product_id': product_id,
                    'quantity': quantity,
                    'response': data.response,
                });

                if (data.response.data.product) {
                    self.trigger('add', {
                        'product': data.response.data.product,
                    });
                }
            });

            return ajax;
        },


        /**
         * Adding products to cart
         *
         * @param products
         * @returns {*|sx.classes.AjaxQuery}
         */
        createAjaxAddProducts: function (products) {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-add-products'));

            /*var products = [
                {
                    'product_id': product_id,
                    'quantity': quantity,
                    'additional': additional,
                },
                {
                    'product_id': product_id,
                    'quantity': quantity,
                    'additional': additional,
                },
            ];*/

            ajax.setData({
                'products': products,
            });

            ajax.onBeforeSend(function (e, data) {
                self.trigger('beforeAddProducts', {
                'products': products,
            });
            });

            ajax.onSuccess(function (e, data) {
                if (self._isCartRefused(data.response)) {
                    return;
                }
                self.set('cartData', data.response.data);

                self.trigger('addProducts', products);

                if (data.response.data.products) {
                    self.trigger('add', {
                        'products': data.response.data.products,
                    });
                }
            });

            return ajax;
        },

        
        /**
         *
         * @param product_id
         * @returns {*|sx.classes.AjaxQuery}
         */
        createAjaxFavoriteAddProduct: function (product_id) {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-favorite-add-product'));

            product_id = Number(product_id);

            ajax.setData({
                'product_id': product_id,
            });

            ajax.onBeforeSend(function (e, data) {
                self.trigger('beforeFavoriteAddProduct', {
                    'product_id': product_id,
                });
            });

            ajax.onSuccess(function (e, data) {
                self.trigger('favoriteAddProduct', {
                    'product_id': product_id,
                    'result': data.response.data,
                });
            });

            return ajax;
        },

        /**
         *
         * @param product_id
         * @returns {*|sx.classes.AjaxQuery}
         */
        createAjaxFavoriteRemoveProduct: function (product_id) {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-favorite-remove-product'));

            product_id = Number(product_id);

            ajax.setData({
                'product_id': product_id,
            });

            ajax.onBeforeSend(function (e, data) {
                self.trigger('beforeFavoriteRemoveProduct', {
                    'product_id': product_id,
                });
            });

            ajax.onSuccess(function (e, data) {

                self.trigger('favoriteRemoveProduct', {
                    'product_id': product_id,
                    'result': data.response.data,
                });
            });

            return ajax;
        },


        /**
         *
         * @param product_id
         * @returns {*|sx.classes.AjaxQuery}
         */
        createAjaxCompareAddProduct: function (product_id) {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-compare-add-product'));

            product_id = Number(product_id);

            ajax.setData({
                'product_id': product_id,
            });

            ajax.onBeforeSend(function (e, data) {
                self.trigger('beforeCompareAddProduct', {
                    'product_id': product_id,
                });
            });

            ajax.onSuccess(function (e, data) {
                self.trigger('compareAddProduct', {
                    'product_id': product_id,
                    'result': data.response.data,
                });
            });

            return ajax;
        },

        /**
         *
         * @param product_id
         * @returns {*|sx.classes.AjaxQuery}
         */
        createAjaxCompareRemoveProduct: function (product_id) {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-compare-remove-product'));

            product_id = Number(product_id);

            ajax.setData({
                'product_id': product_id,
            });

            ajax.onBeforeSend(function (e, data) {
                self.trigger('beforeCompareRemoveProduct', {
                    'product_id': product_id,
                });
            });

            ajax.onSuccess(function (e, data) {

                self.trigger('compareRemoveProduct', {
                    'product_id': product_id,
                    'result': data.response.data,
                });
            });

            return ajax;
        },


        /**
         * Adding product to cart
         *
         * @param product_id
         * @param quantity
         * @param additional
         * @returns {sx.classes.shop._App}
         */
        favoriteAddProduct: function (product_id) {
            this.createAjaxFavoriteAddProduct(product_id).execute();
            return this;
        },

        /**
         * Adding product to cart
         *
         * @param product_id
         * @param quantity
         * @param additional
         * @returns {sx.classes.shop._App}
         */
        addProduct: function (product_id, quantity, additional) {
            this.createAjaxAddProduct(product_id, quantity, additional).execute();
            return this;
        },

        buyOneClick: function (product_id, quantity, phone) {
            this.createAjaxBuyOneClick(product_id, quantity, phone).execute();
            return this;
        },
        
        /**
         * 
         * @param data
         * @returns {event:s}
         */
        addProducts: function (data) {
            this.createAjaxAddProducts(data).execute();
            return this;
        },


        /**
         * Removing the basket position
         *
         * @param basket_id
         * @returns {sx.classes.shop._App}
         */
        removeBasket: function (basket_id) {
            this.createAjaxRemoveBasket(basket_id).execute();
            return this;
        },

        /**
         * Removing the basket position
         *
         * @param basket_id
         * @returns {*|sx.classes.AjaxQuery}
         */
        createAjaxRemoveBasket: function (basket_id) {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-remove-basket'));

            ajax.setData({
                'basket_id': Number(basket_id),
            });

            ajax.onBeforeSend(function (e, data) {
                self.trigger('beforeRemoveBasket', {
                    'basket_id': basket_id,
                });
            });

            ajax.onSuccess(function (e, data) {
                self.set('cartData', data.response.data);

                self.trigger('removeBasket', {
                    'basket_id': basket_id,
                    'response': data.response,
                });

                //Событие remove (аналитика) — только когда позиция действительно удалена
                var eventData = data.response.data && data.response.data.eventData;
                if (eventData && eventData.product) {
                    self.trigger('remove', {
                        'product': eventData.product,
                    });
                }
            });

            return ajax;
        },

        /**
         * Updating the positions of the basket, such as changing the number of
         *
         * @param basket_id
         * @returns {*|sx.classes.AjaxQuery}
         */
        createAjaxUpdateOrder: function (data) {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-order-update'));

            ajax.setData(data);
            ajax.onSuccess(function (e, data) {
                self.set('cartData', data.response.data);
                self.trigger('updateOrder');
            });

            return ajax;
        },
        /**
         * Updating the positions of the basket, such as changing the number of
         *
         * @param basket_id
         * @returns {*|sx.classes.AjaxQuery}
         */
        createAjaxUpdateBasket: function (basket_id, quantity, additional) {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-update-basket'));

            additional = additional || {};

            ajax.setData({
                'basket_id': Number(basket_id),
                'quantity': Number(quantity),
                'additional': additional,
            });

            ajax.onBeforeSend(function (e, data) {
                self.trigger('beforeUpdateBasket', {
                    'basket_id': basket_id,
                    'quantity': quantity,
                });
            });

            ajax.onSuccess(function (e, data) {
                self.set('cartData', data.response.data);

                self.trigger('updateBasket', {
                    'basket_id': basket_id,
                    'quantity': quantity,
                    'response': data.response,
                });

                //События add/remove (аналитика) — только когда количество действительно изменилось
                if (data.response.data.eventData && data.response.data.eventData.product) {
                    if (data.response.data.eventData.event == 'add') {
                        self.trigger('add', {
                            'product': data.response.data.eventData.product,
                        });
                    }
                    if (data.response.data.eventData.event == 'remove') {
                        self.trigger('remove', {
                            'product': data.response.data.eventData.product,
                        });
                    }
                }
            });

            return ajax;
        },

        /**
         * Updating the positions of the basket, such as changing the number of
         *
         * @param basket_id
         * @param quantity
         * @param additional
         * @returns {sx.classes.shop._App}
         */
        updateBasket: function (basket_id, quantity, additional) {
            this.createAjaxUpdateBasket(basket_id, quantity, additional).execute();
            return this;
        },


        /**
         * Cleaning the entire basket
         *
         * @returns {*|sx.classes.AjaxQuery}
         */
        createAjaxClearCart: function () {
            var self = this;
            var ajax = sx.ajax.preparePostQuery(this.get('backend-clear-cart'));

            ajax.onBeforeSend(function (e, data) {
                self.trigger('beforeClearCart');
            });

            ajax.onSuccess(function (e, data) {
                self.set('cartData', data.response.data);

                self.trigger('clearCart', {
                    'response': data.response,
                });
            });

            return ajax;
        },


        /**
         * Cleaning the entire basket
         *
         * @returns {sx.classes.shop._App}
         */
        clearCart: function () {
            this.createAjaxClearCart().execute();
            return this;
        },


        /**
         * @returns {*}
         */
        getCartData: function() {
            return this.get('cartData');
        },
        /**
         * Number of items in basket
         *
         * @returns {Number|number}
         */
        getCountShopBaskets: function () {
            return Number(this.get('cartData').countShopBaskets);
        },


        /**
         * TODO: is deprecated;
         *
         * Save the state of the basket data about the customer type.
         *
         * @param buyer
         */
        saveBuyer: function (buyer) {
            var self = this;

            this.trigger('beforeSaveBuyer');

            var ajax = this.ajaxQuery().setUrl(this.get('backend-update-buyer'));
            ajax.setData({
                'buyer': buyer
            });

            ajax.onSuccess(function (e, data) {
                self.trigger('saveBuyer', {
                    'response': data.response,
                });
            });

            ajax.execute();
        }
    });

    sx.classes.shop.App = sx.classes.shop._App.extend({});

})(sx, sx.$, sx._);
