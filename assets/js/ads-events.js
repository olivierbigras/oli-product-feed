/**
 * Oli Product Feed — Google Ads remarketing events (add_to_cart).
 *
 * Listens to classic WooCommerce buttons, custom product forms that post
 * add-to-cart, and WooCommerce Blocks cart events when wp.hooks is present.
 */
(function () {
	'use strict';

	var data = window.oliprfeAdsData || { products: {}, currency_minor_unit: 2, item_id_prefix: '', group: 'OLIPRFE' };

	function prefixId(id) {
		return String(data.item_id_prefix || '') + String(id);
	}

	function itemFromProduct(product, quantity) {
		var out = {
			id: prefixId(product.id),
			quantity: quantity,
			google_business_vertical: 'retail'
		};
		if (product.name) {
			out.name = product.name;
		}
		if (product.categories && product.categories.length) {
			out.category = product.categories[0].name;
		}
		if (product.prices && product.prices.price) {
			out.price = parseInt(product.prices.price, 10) / Math.pow(10, product.prices.currency_minor_unit);
		}
		return out;
	}

	function enrich(product) {
		var stored = data.products && data.products[product.id];
		if (stored) {
			product.name = stored.name;
			product.prices = {
				price: Math.round(stored.price * Math.pow(10, data.currency_minor_unit)),
				currency_minor_unit: data.currency_minor_unit
			};
		}
		return product;
	}

	function sendAddToCart(product, quantity) {
		if (typeof window.gtag !== 'function') {
			return;
		}
		window.gtag('event', 'add_to_cart', {
			send_to: data.group || 'OLIPRFE',
			ecomm_pagetype: 'cart',
			event_category: 'ecommerce',
			items: [itemFromProduct(product, quantity)]
		});
	}

	function onLoopClick(event) {
		var el = event.currentTarget;
		var dataset = el.dataset || {};
		var product = enrich({ id: dataset.product_id });
		sendAddToCart(product, dataset.quantity || 1);
	}

	function onFormSubmit(event) {
		var form = event.target;
		if (!form || !form.querySelector) {
			return;
		}
		var add = form.querySelector('[name="add-to-cart"]');
		if (!add || !add.value) {
			return;
		}
		var variation = form.querySelector('[name="variation_id"]');
		var qtyInput = form.querySelector('[name="quantity"]');
		var id = parseInt(variation && variation.value ? variation.value : add.value, 10);
		if (!id) {
			return;
		}
		var qty = qtyInput ? parseInt(qtyInput.value, 10) : 1;
		if (!qty || qty < 1) {
			qty = 1;
		}
		sendAddToCart(enrich({ id: id }), qty);
	}

	function bind() {
		document.querySelectorAll('.add_to_cart_button:not(.product_type_variable):not(.product_type_grouped):not(.wc-block-components-product-button__button)').forEach(function (btn) {
			btn.addEventListener('click', onLoopClick);
		});
		document.querySelectorAll('[data-block-name="woocommerce/product-button"] > .add_to_cart_button:not(.product_type_variable):not(.product_type_grouped)').forEach(function (btn) {
			btn.addEventListener('click', onLoopClick);
		});
		document.querySelectorAll('.single_add_to_cart_button').forEach(function (btn) {
			btn.addEventListener('click', function (event) {
				var form = event.target.closest('form.cart') || event.target.closest('form');
				if (!form) {
					return;
				}
				onFormSubmit({ target: form });
			});
		});
		document.querySelectorAll('form').forEach(function (form) {
			if (!form.querySelector('[name="add-to-cart"]')) {
				return;
			}
			form.addEventListener('submit', onFormSubmit);
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', bind);
	} else {
		bind();
	}

	if (window.wp && window.wp.hooks && typeof window.wp.hooks.addAction === 'function') {
		window.wp.hooks.addAction('experimental__woocommerce_blocks-cart-add-item', 'oli-product-feed', function (payload) {
			var product = payload && payload.product ? payload.product : {};
			var quantity = payload && payload.quantity ? payload.quantity : 1;
			sendAddToCart(product, quantity);
		});
	}

	if (typeof window.jQuery === 'function') {
		window.jQuery(document).on('found_variation', 'form.cart, form', function (event, variation) {
			if (variation && variation.variation_id) {
				if (!data.products) {
					data.products = {};
				}
				data.products[variation.variation_id] = {
					name: variation.display_name,
					price: variation.display_price
				};
			}
		});
	}
})();
