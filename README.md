# DROPE Delivery

Free restaurant ordering and delivery for WordPress: an online menu on your own link, a live order manager, a POS for the counter, Pix payments and receipt printing. No WooCommerce, no per-order fees.

> **Language:** the plugin is in Brazilian Portuguese (pt-BR) and built for Brazil (Pix, address lookup by CEP, BRL). An English version is being considered. Open an issue if you'd use it.

**Demo:** https://delivery.dropestore.com (a fictional burger place; test orders are never charged or delivered. The demo also runs the paid PRO plugin and add-ons, and its "Sobre esta demonstração" page says which parts are free.)

## What the free plugin does

No time limit and no order cap.

- **Storefront:** mobile-first menu with categories, search, photos and option groups (sizes, flavors, extras with min/max). It works with any theme, and there are Gutenberg blocks, Elementor widgets and shortcodes for custom layouts. Customers can install it on their phone like an app.
- **Checkout:** delivery or pickup, address by CEP, delivery fee by neighborhood or postcode range, minimum order.
- **Payments:** Pix with the store's own key (QR code + copy/paste), cash with change, card machine on delivery. No payment gateway in between.
- **Orders:** a live order board with a sound for every new order, order stages, a tracking page for the customer, and history with search and filters.
- **POS** for counter and phone orders, with the same menu and prices.
- **Printing** on thermal (58 and 80 mm) and 76 mm dot-matrix printers.
- **Menu:** selling hours per category and per product, and one-tap pause for sold-out items.
- **Opening hours** that open and close the store automatically.
- **Customers and sales:** customer list with history and total spent, coupons (percentage or fixed, minimum order, usage limit, first order, expiry).
- **WhatsApp notifications (optional)** through a Drope CRM account. Nothing is sent before the owner connects it.

## Under the hood

- Doesn't need WooCommerce: it uses its own database tables. An order is saved whole or not at all, and nothing slow runs while the customer waits.
- Admin in React, storefront in Alpine.js, compiled with Vite and Tailwind CSS into `assets/`. The TypeScript sources are in `src/`.
- Multisite: each site is a separate store with its own data.
- Takes part in WordPress's personal data export and erase tools (LGPD).
- Makes no external requests until the owner connects the optional WhatsApp integration. `readme.txt` (section "External services") lists exactly what is sent, and when.
- Deleting the plugin keeps the store's data. To remove everything, add `define( 'DROPE_DELIVERY_REMOVE_ALL_DATA', true );` to `wp-config.php` first.

## Requirements

- WordPress 6.4 or later
- PHP 8.1 or later

## Installation

1. Download `drope-delivery.zip` from the [latest release](https://github.com/dropestore/drope-delivery/releases/latest) or from https://dropestore.com/downloads/drope-delivery.
2. In WordPress, go to Plugins → Add New → Upload Plugin, choose the zip, then install and activate it.
3. The welcome screen walks you through creating the store pages, logo, opening hours, payment methods and delivery.

New versions arrive through the regular WordPress Plugins screen, served from dropestore.com.

## PRO and add-ons

DROPE also sells a [PRO plugin](https://dropestore.com/drope-delivery/#pro) and add-ons (online payments, scheduled orders, stock, delivery drivers, kitchen display, QR table ordering, loyalty, cashback and more). They are separate plugins: this one works on its own and isn't a trial. The free version shows a small "Feito com DROPE Delivery" link in the store footer.

---

## Em português

O DROPE Delivery transforma o seu site WordPress num delivery completo: cardápio online com o seu link, gestor de pedidos ao vivo, PDV, Pix na sua chave e impressão. Não precisa do WooCommerce e não tem taxa por pedido. A descrição completa está no [`readme.txt`](readme.txt).

## License

[GPLv2 or later](LICENSE).
