<?php
/**
 * La prova del punto 1: un ordine cancellato non deve lasciare niente dietro.
 */
global $wpdb;

$ok = 0;
$ko = 0;

$prova = function ( string $che, bool $vero, string $piu = '' ) use ( &$ok, &$ko ) {
	if ( $vero ) {
		++$ok;
		WP_CLI::log( '  PASS  ' . $che );
		return;
	}
	++$ko;
	WP_CLI::log( '  FAIL  ' . $che . ( '' === $piu ? '' : ' -- ' . $piu ) );
};

$pid = wc_get_products( array( 'limit' => 1, 'return' => 'ids' ) )[0];

$o = wc_create_order();
$o->add_product( wc_get_product( $pid ), 2 );
$o->set_currency( 'EUR' );
$o->set_payment_method( 'stripe' );
$o->set_date_created( '2026-06-15 12:00:00' );
$o->calculate_totals( false );
$o->save();
$o->update_status( 'completed' );

$id = $o->get_id();

$conta = static function ( string $t ) use ( $wpdb, $id ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM wp_oxyprofit_{$t} WHERE order_id = %d", $id ) );
};

$prova( 'l\'ordine ha una riga di profitto', $conta( 'order_profit' ) > 0 );
$prova( 'ha le righe di dettaglio', $conta( 'order_item_profit' ) > 0 );
$prova( 'ha gli eventi', $conta( 'profit_ledger' ) > 0 );

$wpdb->query( 'DELETE FROM wp_oxyprofit_dirty_days' );

wc_get_order( $id )->delete( true );

$prova( 'cancellato: niente riga di profitto', 0 === $conta( 'order_profit' ), $conta( 'order_profit' ) . ' righe' );
$prova( 'cancellato: niente dettaglio', 0 === $conta( 'order_item_profit' ) );
$prova( 'cancellato: niente eventi', 0 === $conta( 'profit_ledger' ) );

$sporchi = $wpdb->get_col( 'SELECT date_local FROM wp_oxyprofit_dirty_days' );

$prova(
	'la giornata e\' segnata da rifare',
	in_array( '2026-06-15', array_map( 'strval', $sporchi ), true ),
	implode( ',', $sporchi )
);

WP_CLI::log( sprintf( '%d passati, %d falliti', $ok, $ko ) );
