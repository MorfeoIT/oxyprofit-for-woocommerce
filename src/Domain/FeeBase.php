<?php
/**
 * What a percentage fee is a percentage of.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * Payment processors disagree about this, and the difference is real money.
 *
 * Most charge on the whole amount they move, shipping included. Marketplaces
 * often charge on the goods only. Getting it wrong is a systematic error in
 * every order, not a rounding difference, so the base is declared per rule
 * rather than assumed.
 *
 * See docs/profit-formulas.md section 5.3.
 */
enum FeeBase: string {

	/**
	 * Revenue for the goods, after discounts. What the items actually earned.
	 */
	case PRODUCT_REVENUE_NET = 'product_revenue_net';

	/**
	 * Revenue for the goods at list price, before discounts. Used by affiliate
	 * schemes that pay on the catalogue price.
	 */
	case PRODUCT_REVENUE_GROSS = 'product_revenue_gross';

	/**
	 * Goods after discounts, plus shipping, as the reports count them: without
	 * tax unless the reports include it.
	 */
	case ORDER_TOTAL = 'order_total';

	/**
	 * What the customer actually paid, tax included. The usual base for a
	 * payment gateway, which takes its share of all the money it moves and
	 * neither knows nor cares that part of it is VAT.
	 */
	case AMOUNT_PAID = 'amount_paid';
}
