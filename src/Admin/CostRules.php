<?php
/**
 * Where payment fees, shipping costs and other per-order costs are written down.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Admin;

use Oxysoft\OxyProfit\Domain\FeeBase;
use Oxysoft\OxyProfit\Domain\FeeRule;
use Oxysoft\OxyProfit\Domain\FeeType;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Domain\RuleConditions;
use Oxysoft\OxyProfit\Persistence\CostRuleRepository;
use Oxysoft\OxyProfit\Service\RuleBackfill;
use Oxysoft\OxyProfit\Support\Capabilities;

/**
 * The "Fees and shipping" tab of the Costs screen.
 *
 * A rule is a percentage, a fixed amount, or both, taken on a declared base and
 * limited to a payment method, a shipping method or a country. The engine knows
 * more conditions than this form offers; a rule that has them keeps them when
 * it is edited here, and the list says they are there.
 */
final class CostRules {

	/**
	 * The tab's key on the Costs screen.
	 */
	public const TAB = 'rules';

	public const SAVE_ACTION   = 'oxyprofit_save_rule';
	public const TOGGLE_ACTION = 'oxyprofit_toggle_rule';
	public const DELETE_ACTION = 'oxyprofit_delete_rule';
	public const APPLY_ACTION  = 'oxyprofit_apply_rules_now';

	/**
	 * How long a refused form is kept so that nothing has to be typed twice.
	 */
	private const HOLD = 300;

	/**
	 * Take the rules and what applies them to the past.
	 *
	 * @param CostRuleRepository $rules    Rule storage.
	 * @param RuleBackfill       $backfill Reprices orders already counted.
	 */
	public function __construct(
		private readonly CostRuleRepository $rules,
		private readonly RuleBackfill $backfill
	) {
	}

	/**
	 * Register the handlers. The Costs screen draws the tab.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'handle_save' ) );
		add_action( 'admin_post_' . self::TOGGLE_ACTION, array( $this, 'handle_toggle' ) );
		add_action( 'admin_post_' . self::DELETE_ACTION, array( $this, 'handle_delete' ) );
		add_action( 'admin_post_' . self::APPLY_ACTION, array( $this, 'handle_apply' ) );
	}

	/**
	 * Whether the current user may see the tab.
	 *
	 * @return bool
	 */
	public static function is_visible(): bool {
		return current_user_can( Capabilities::VIEW_COSTS );
	}

	// ---------------------------------------------------------------- the tab.

	/**
	 * Draw the tab.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! self::is_visible() ) {
			wp_die( esc_html__( 'You are not allowed to see costs.', 'oxyprofit-for-woocommerce' ) );
		}

		$may_edit = current_user_can( Capabilities::EDIT_COSTS );
		$rules    = $this->rules->all();

		$this->notices();

		printf(
			'<p>%s</p>',
			esc_html__(
				'What an order costs besides the goods: the fee of the payment method, what the courier charges you, a marketplace commission. Each rule is a percentage, a fixed amount, or both.',
				'oxyprofit-for-woocommerce'
			)
		);

		$this->table( $rules, $may_edit );

		if ( $may_edit ) {
			$this->form();

			if ( array() !== $rules ) {
				$this->apply_form();
			}
		}
	}

	/**
	 * The rules there are.
	 *
	 * @param list<FeeRule> $rules    Every rule.
	 * @param bool          $may_edit Whether to offer the actions.
	 * @return void
	 */
	private function table( array $rules, bool $may_edit ): void {
		if ( array() === $rules ) {
			printf(
				'<div class="notice notice-info inline"><p>%s</p></div>',
				esc_html__(
					'No rule yet, so no payment fee and no shipping cost is being taken off the profit of your orders.',
					'oxyprofit-for-woocommerce'
				)
			);

			return;
		}

		echo '<table class="widefat striped oxyprofit-report"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Rule', 'oxyprofit-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Cost', 'oxyprofit-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'When', 'oxyprofit-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Status', 'oxyprofit-for-woocommerce' ) );

		if ( $may_edit ) {
			printf( '<th>%s</th>', esc_html__( 'Actions', 'oxyprofit-for-woocommerce' ) );
		}

		echo '</tr></thead><tbody>';

		foreach ( $rules as $rule ) {
			echo '<tr>';

			printf(
				'<td><strong>%s</strong><br /><span class="description">%s</span></td>',
				esc_html( '' === $rule->label ? sprintf( '#%d', $rule->id ) : $rule->label ),
				esc_html( self::types()[ $rule->type->value ] ?? $rule->type->value )
			);

			printf(
				'<td>%s%s</td>',
				esc_html( $this->cost_in_words( $rule ) ),
				$rule->stackable
					? sprintf( '<br /><span class="description">%s</span>', esc_html__( 'on top of the others', 'oxyprofit-for-woocommerce' ) )
					: ''
			);

			printf( '<td>%s</td>', esc_html( $this->conditions_in_words( $rule->conditions ) ) );

			printf(
				'<td>%s</td>',
				$rule->enabled
					? esc_html__( 'on', 'oxyprofit-for-woocommerce' )
					: sprintf( '<span class="oxyprofit-tag">%s</span>', esc_html__( 'off', 'oxyprofit-for-woocommerce' ) )
			);

			if ( $may_edit ) {
				$this->actions( $rule );
			}

			echo '</tr>';
		}

		echo '</tbody></table>';

		printf(
			'<p class="description">%s</p>',
			esc_html__(
				'When several rules of the same kind fit an order, only the most specific one is used, unless a rule is marked to be added on top.',
				'oxyprofit-for-woocommerce'
			)
		);
	}

	/**
	 * Edit, switch and delete, for one row.
	 *
	 * @param FeeRule $rule The rule.
	 * @return void
	 */
	private function actions( FeeRule $rule ): void {
		echo '<td class="oxyprofit-actions">';

		printf(
			'<a class="button button-small" href="%s">%s</a> ',
			esc_url( self::url( array( 'rule' => $rule->id ) ) . '#oxyprofit-rule-form' ),
			esc_html__( 'Edit', 'oxyprofit-for-woocommerce' )
		);

		$this->row_button(
			self::TOGGLE_ACTION,
			$rule->id,
			$rule->enabled ? __( 'Turn off', 'oxyprofit-for-woocommerce' ) : __( 'Turn on', 'oxyprofit-for-woocommerce' ),
			''
		);

		$this->row_button(
			self::DELETE_ACTION,
			$rule->id,
			__( 'Delete', 'oxyprofit-for-woocommerce' ),
			__( 'Delete this rule? Orders already counted keep the cost it gave them.', 'oxyprofit-for-woocommerce' )
		);

		echo '</td>';
	}

	/**
	 * One button that posts.
	 *
	 * @param string $action  Admin-post action.
	 * @param int    $rule_id Rule it acts on.
	 * @param string $label   Button label.
	 * @param string $confirm Question to ask first, empty for none.
	 * @return void
	 */
	private function row_button( string $action, int $rule_id, string $label, string $confirm ): void {
		printf(
			'<form method="post" action="%s"%s>',
			esc_url( admin_url( 'admin-post.php' ) ),
			'' === $confirm ? '' : sprintf( ' onsubmit="return confirm(\'%s\');"', esc_js( $confirm ) )
		);

		wp_nonce_field( $action . '_' . $rule_id, '_oxyprofit_nonce', false );

		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $action ) );
		printf( '<input type="hidden" name="rule_id" value="%d" />', (int) $rule_id );
		printf( '<button type="submit" class="button button-small">%s</button></form> ', esc_html( $label ) );
	}

	/**
	 * The form for a new rule, or for the one being edited.
	 *
	 * @return void
	 */
	private function form(): void {
		$values  = $this->form_values();
		$editing = (int) $values['rule_id'] > 0;
		$symbol  = html_entity_decode( get_woocommerce_currency_symbol( $values['currency'] ), ENT_QUOTES, 'UTF-8' );

		echo '<div class="oxyprofit-panel" id="oxyprofit-rule-form"><h2>';
		echo $editing
			? esc_html__( 'Edit the rule', 'oxyprofit-for-woocommerce' )
			: esc_html__( 'Add a rule', 'oxyprofit-for-woocommerce' );
		echo '</h2>';

		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );

		wp_nonce_field( self::SAVE_ACTION, '_oxyprofit_nonce' );

		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::SAVE_ACTION ) );
		printf( '<input type="hidden" name="rule_id" value="%d" />', (int) $values['rule_id'] );

		echo '<table class="form-table" role="presentation"><tbody>';

		$this->row( 'type', __( 'What it is', 'oxyprofit-for-woocommerce' ) );
		$this->select( 'type', self::types(), $values['type'] );
		$this->end_row( '' );

		$this->row( 'label', __( 'Name', 'oxyprofit-for-woocommerce' ) );
		printf(
			'<input type="text" class="regular-text" id="oxyprofit-rule-label" name="label" maxlength="190" value="%s" placeholder="%s" />',
			esc_attr( $values['label'] ),
			esc_attr__( 'Card payments', 'oxyprofit-for-woocommerce' )
		);
		$this->end_row( __( 'For you, to recognise it. Left empty, the kind of cost is used.', 'oxyprofit-for-woocommerce' ) );

		$this->row( 'percentage', __( 'Percentage', 'oxyprofit-for-woocommerce' ) );
		printf(
			'<input type="text" inputmode="decimal" class="oxyprofit-cost" id="oxyprofit-rule-percentage" name="percentage" value="%s" /> %%',
			esc_attr( $values['percentage'] )
		);
		$this->end_row( '' );

		$this->row( 'fixed', __( 'Fixed amount per order', 'oxyprofit-for-woocommerce' ) );
		printf(
			'<input type="text" inputmode="decimal" class="oxyprofit-cost" id="oxyprofit-rule-fixed" name="fixed" value="%s" /> %s',
			esc_attr( $values['fixed'] ),
			esc_html( $symbol )
		);
		$this->end_row( __( 'Fill in one of the two, or both: they are added together.', 'oxyprofit-for-woocommerce' ) );

		$this->row( 'base', __( 'The percentage is taken on', 'oxyprofit-for-woocommerce' ) );
		$this->select( 'base', self::bases(), $values['base'] );
		$this->end_row( __( 'Payment providers charge on the whole payment, VAT included.', 'oxyprofit-for-woocommerce' ) );

		$this->row( 'gateway', __( 'Payment method', 'oxyprofit-for-woocommerce' ) );
		$this->select( 'gateway', $this->with_any( self::gateways(), $values['gateway'] ), $values['gateway'] );
		$this->end_row( '' );

		$this->row( 'shipping_method', __( 'Shipping method', 'oxyprofit-for-woocommerce' ) );
		$this->select( 'shipping_method', $this->with_any( self::shipping_methods(), $values['shipping_method'] ), $values['shipping_method'] );
		$this->end_row( __( 'A shipping cost never applies to an order that ships nothing.', 'oxyprofit-for-woocommerce' ) );

		$this->row( 'country', __( 'Billing country', 'oxyprofit-for-woocommerce' ) );
		$this->select( 'country', $this->with_any( self::countries(), $values['country'] ), $values['country'] );
		$this->end_row( '' );

		$this->row( 'stackable', __( 'Together with others', 'oxyprofit-for-woocommerce' ) );
		printf(
			'<label><input type="checkbox" id="oxyprofit-rule-stackable" name="stackable" value="1"%s /> %s</label>',
			checked( $values['stackable'], '1', false ),
			esc_html__( 'Add this cost on top of the rule that already applies', 'oxyprofit-for-woocommerce' )
		);
		$this->end_row( '' );

		echo '</tbody></table><p class="oxyprofit-save">';

		printf(
			'<button type="submit" class="button button-primary">%s</button>',
			esc_html__( 'Save the rule', 'oxyprofit-for-woocommerce' )
		);

		if ( $editing ) {
			printf(
				' <a class="button" href="%s">%s</a>',
				esc_url( self::url() ),
				esc_html__( 'Cancel', 'oxyprofit-for-woocommerce' )
			);
		}

		printf(
			'<span class="description">%s</span></p></form></div>',
			esc_html__(
				'It applies to the orders counted from now on. Orders already counted keep the rules they were counted with.',
				'oxyprofit-for-woocommerce'
			)
		);
	}

	/**
	 * Applying today's rules to orders already counted.
	 *
	 * @return void
	 */
	private function apply_form(): void {
		echo '<div class="oxyprofit-panel"><h2>';
		esc_html_e( 'Orders already counted', 'oxyprofit-for-woocommerce' );
		echo '</h2>';

		if ( $this->backfill->is_running() ) {
			printf(
				'<p>%s</p></div>',
				esc_html__( 'Past orders are being recalculated in the background. Reload this page in a moment.', 'oxyprofit-for-woocommerce' )
			);

			return;
		}

		printf(
			'<p>%s</p>',
			esc_html__(
				'If a fee was there all along and you are only writing it down now, apply the rules that are on today to past orders too. Their profit will change; the figures they had stay in the ledger.',
				'oxyprofit-for-woocommerce'
			)
		);

		printf(
			'<form method="post" action="%s" class="oxyprofit-save" onsubmit="return confirm(\'%s\');">',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_js( __( 'Recalculate the orders from this date with the rules that are on today?', 'oxyprofit-for-woocommerce' ) )
		);

		wp_nonce_field( self::APPLY_ACTION, '_oxyprofit_nonce', false );

		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::APPLY_ACTION ) );
		printf(
			'<label for="oxyprofit-apply-from">%s</label> <input type="date" id="oxyprofit-apply-from" name="from" value="%s" required /> ',
			esc_html__( 'Orders from', 'oxyprofit-for-woocommerce' ),
			esc_attr( current_time( 'Y-m-01' ) )
		);
		printf(
			'<button type="submit" class="button">%s</button></form></div>',
			esc_html__( 'Apply today\'s rules', 'oxyprofit-for-woocommerce' )
		);
	}

	/**
	 * Say what happened.
	 *
	 * @return void
	 */
	private function notices(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading back a redirect's own argument.
		$outcome = isset( $_GET['outcome'] ) ? sanitize_key( wp_unslash( (string) $_GET['outcome'] ) ) : '';

		$good = array(
			'saved'   => __( 'Rule saved.', 'oxyprofit-for-woocommerce' ),
			'on'      => __( 'Rule turned on.', 'oxyprofit-for-woocommerce' ),
			'off'     => __( 'Rule turned off.', 'oxyprofit-for-woocommerce' ),
			'deleted' => __( 'Rule deleted.', 'oxyprofit-for-woocommerce' ),
			'applied' => __( 'Recalculation started. It runs in the background.', 'oxyprofit-for-woocommerce' ),
		);

		$bad = array(
			'percentage' => __( 'The percentage must be a number from 0 to 100, with at most two decimals. Nothing was saved.', 'oxyprofit-for-woocommerce' ),
			'fixed'      => __( 'The fixed amount is not a valid amount. Nothing was saved.', 'oxyprofit-for-woocommerce' ),
			'empty'      => __( 'Write a percentage, a fixed amount, or both. Nothing was saved.', 'oxyprofit-for-woocommerce' ),
			'date'       => __( 'That is not a valid date. Nothing was recalculated.', 'oxyprofit-for-woocommerce' ),
			'missing'    => __( 'That rule no longer exists.', 'oxyprofit-for-woocommerce' ),
			'storage'    => __( 'The database refused the change. Nothing was saved.', 'oxyprofit-for-woocommerce' ),
		);

		if ( isset( $good[ $outcome ] ) ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $good[ $outcome ] ) );
		} elseif ( isset( $bad[ $outcome ] ) ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $bad[ $outcome ] ) );
		}
	}

	// --------------------------------------------------------------- handlers.

	/**
	 * Store the rule that was posted.
	 *
	 * @return void
	 */
	public function handle_save(): void {
		$this->refuse_unless_allowed();

		check_admin_referer( self::SAVE_ACTION, '_oxyprofit_nonce' );

		$typed   = $this->posted();
		$rule_id = (int) $typed['rule_id'];
		$before  = $rule_id > 0 ? $this->rules->find( $rule_id ) : null;

		if ( $rule_id > 0 && null === $before ) {
			$this->back( 'missing' );
		}

		try {
			$percentage = FeeRule::percentage_from_string( $typed['percentage'] );
		} catch ( \InvalidArgumentException $e ) {
			$this->refuse( 'percentage', $typed );
		}

		try {
			$fixed = Money::from_decimal_string( '' === $typed['fixed'] ? '0' : $typed['fixed'], get_woocommerce_currency() );
		} catch ( \InvalidArgumentException $e ) {
			$this->refuse( 'fixed', $typed );
		}

		if ( $fixed->is_negative() ) {
			$this->refuse( 'fixed', $typed );
		}

		if ( 0 === $percentage && $fixed->is_zero() ) {
			$this->refuse( 'empty', $typed );
		}

		$type = FeeType::from( $typed['type'] );

		$saved = $this->rules->save(
			new FeeRule(
				$rule_id,
				$type,
				'' === $typed['label'] ? self::types()[ $type->value ] : $typed['label'],
				$percentage,
				$fixed,
				FeeBase::from( $typed['base'] ),
				$this->conditions( $typed, $before ),
				$before->priority ?? 10,
				'1' === $typed['stackable'],
				$before->enabled ?? true
			),
			get_current_user_id()
		);

		if ( 0 === $saved ) {
			$this->refuse( 'storage', $typed );
		}

		$this->back( 'saved' );
	}

	/**
	 * Switch a rule on or off.
	 *
	 * @return void
	 */
	public function handle_toggle(): void {
		$rule = $this->rule_acted_on( self::TOGGLE_ACTION );

		$saved = $this->rules->save(
			new FeeRule(
				$rule->id,
				$rule->type,
				$rule->label,
				$rule->percentage_bp,
				$rule->fixed,
				$rule->base,
				$rule->conditions,
				$rule->priority,
				$rule->stackable,
				! $rule->enabled
			),
			get_current_user_id()
		);

		if ( 0 === $saved ) {
			$this->back( 'storage' );
		}

		$this->back( $rule->enabled ? 'off' : 'on' );
	}

	/**
	 * Delete a rule.
	 *
	 * @return void
	 */
	public function handle_delete(): void {
		$rule = $this->rule_acted_on( self::DELETE_ACTION );

		$this->back( $this->rules->delete( $rule->id ) ? 'deleted' : 'storage' );
	}

	/**
	 * Reprice past orders with today's rules.
	 *
	 * @return void
	 */
	public function handle_apply(): void {
		$this->refuse_unless_allowed();

		check_admin_referer( self::APPLY_ACTION, '_oxyprofit_nonce' );

		$from  = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['from'] ) ) : '';
		$parts = array_map( 'intval', explode( '-', $from ) );

		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! checkdate( $parts[1], $parts[2], $parts[0] ) ) {
			$this->back( 'date' );
		}

		$this->backfill->start( $from, get_current_user_id() );

		$this->back( 'applied' );
	}

	/**
	 * Stop anybody who may not change costs.
	 *
	 * @return void
	 */
	private function refuse_unless_allowed(): void {
		if ( ! current_user_can( Capabilities::EDIT_COSTS ) ) {
			wp_die( esc_html__( 'You are not allowed to change costs.', 'oxyprofit-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * The rule a row's button was pressed on, once the request is proven.
	 *
	 * @param string $action Admin-post action.
	 * @return FeeRule
	 */
	private function rule_acted_on( string $action ): FeeRule {
		$this->refuse_unless_allowed();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The id is part of the nonce verified on the next line.
		$rule_id = isset( $_POST['rule_id'] ) ? absint( wp_unslash( $_POST['rule_id'] ) ) : 0;

		check_admin_referer( $action . '_' . $rule_id, '_oxyprofit_nonce' );

		$rule = $this->rules->find( $rule_id );

		if ( null === $rule ) {
			$this->back( 'missing' );
		}

		return $rule;
	}

	/**
	 * What the form sent, cleaned, with unknown choices replaced by safe ones.
	 *
	 * @return array{rule_id: string, type: string, label: string, percentage: string, fixed: string, base: string, gateway: string, shipping_method: string, country: string, stackable: string, currency: string}
	 */
	private function posted(): array {
		$text = static function ( string $key ): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_save() verified it before calling this.
			return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) ) : '';
		};

		$type = $text( 'type' );
		$base = $text( 'base' );

		return array(
			'rule_id'         => (string) absint( $text( 'rule_id' ) ),
			'type'            => isset( self::types()[ $type ] ) ? $type : FeeType::GATEWAY->value,
			'label'           => mb_substr( $text( 'label' ), 0, 190 ),
			'percentage'      => $text( 'percentage' ),
			'fixed'           => $text( 'fixed' ),
			'base'            => isset( self::bases()[ $base ] ) ? $base : FeeBase::AMOUNT_PAID->value,
			'gateway'         => $text( 'gateway' ),
			'shipping_method' => $text( 'shipping_method' ),
			'country'         => $text( 'country' ),
			'stackable'       => '1' === $text( 'stackable' ) ? '1' : '',
			'currency'        => get_woocommerce_currency(),
		);
	}

	/**
	 * The conditions to store: the form's three, and whatever else was there.
	 *
	 * @param array<string, string> $typed  What the form sent.
	 * @param FeeRule|null          $before The rule being edited.
	 * @return RuleConditions
	 */
	private function conditions( array $typed, ?FeeRule $before ): RuleConditions {
		$kept = null === $before ? array() : $before->conditions->to_array();

		// An empty choice means "any", which from_array() reads as no condition.
		foreach ( array( 'gateway', 'shipping_method', 'country' ) as $key ) {
			$kept[ $key ] = $typed[ $key ];
		}

		return RuleConditions::from_array( $kept );
	}

	/**
	 * Go back with an error, keeping what was typed.
	 *
	 * @param string                $reason Why it was refused.
	 * @param array<string, string> $typed  What the form sent.
	 * @return never
	 */
	private function refuse( string $reason, array $typed ): never {
		set_transient( $this->form_key(), $typed, self::HOLD );

		$this->back( $reason, (int) $typed['rule_id'] );
	}

	/**
	 * Back to the tab.
	 *
	 * @param string $outcome What happened.
	 * @param int    $rule_id Rule to keep open, 0 for none.
	 * @return never
	 */
	private function back( string $outcome, int $rule_id = 0 ): never {
		$args = array( 'outcome' => $outcome );

		if ( $rule_id > 0 ) {
			$args['rule'] = $rule_id;
		}

		wp_safe_redirect( self::url( $args ) );

		exit;
	}

	// ----------------------------------------------------------------- pieces.

	/**
	 * What the form starts with: a refused attempt, the rule being edited, or
	 * the usual shape of a payment fee.
	 *
	 * @return array{rule_id: string, type: string, label: string, percentage: string, fixed: string, base: string, gateway: string, shipping_method: string, country: string, stackable: string, currency: string}
	 */
	private function form_values(): array {
		$values = array(
			'rule_id'         => '0',
			'type'            => FeeType::GATEWAY->value,
			'label'           => '',
			'percentage'      => '',
			'fixed'           => '',
			'base'            => FeeBase::AMOUNT_PAID->value,
			'gateway'         => '',
			'shipping_method' => '',
			'country'         => '',
			'stackable'       => '',
			'currency'        => get_woocommerce_currency(),
		);

		$held = get_transient( $this->form_key() );

		if ( is_array( $held ) ) {
			delete_transient( $this->form_key() );

			foreach ( $values as $key => $default ) {
				$values[ $key ] = isset( $held[ $key ] ) ? (string) $held[ $key ] : $default;
			}

			return $values;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Opening a rule in the form is a read.
		$asked = isset( $_GET['rule'] ) ? absint( wp_unslash( $_GET['rule'] ) ) : 0;
		$rule  = $asked > 0 ? $this->rules->find( $asked ) : null;

		if ( null === $rule ) {
			return $values;
		}

		return array(
			'rule_id'         => (string) $rule->id,
			'type'            => $rule->type->value,
			'label'           => $rule->label,
			'percentage'      => 0 === $rule->percentage_bp ? '' : $this->percentage( $rule->percentage_bp ),
			'fixed'           => $rule->fixed->is_zero() ? '' : $rule->fixed->to_decimal_string(),
			'base'            => $rule->base->value,
			'gateway'         => (string) $rule->conditions->gateway,
			'shipping_method' => (string) $rule->conditions->shipping_method,
			'country'         => (string) $rule->conditions->country,
			'stackable'       => $rule->stackable ? '1' : '',
			'currency'        => get_woocommerce_currency(),
		);
	}

	/**
	 * Where a refused form is held. Per user, so nobody sees another's.
	 *
	 * @return string
	 */
	private function form_key(): string {
		return 'oxyprofit_ruleform_' . get_current_user_id();
	}

	/**
	 * Open a row of the form.
	 *
	 * @param string $field Field name.
	 * @param string $label Its label.
	 * @return void
	 */
	private function row( string $field, string $label ): void {
		printf( '<tr><th scope="row"><label for="oxyprofit-rule-%s">%s</label></th><td>', esc_attr( $field ), esc_html( $label ) );
	}

	/**
	 * Close a row of the form.
	 *
	 * @param string $help Explanation, empty for none.
	 * @return void
	 */
	private function end_row( string $help ): void {
		if ( '' !== $help ) {
			printf( '<p class="description">%s</p>', esc_html( $help ) );
		}

		echo '</td></tr>';
	}

	/**
	 * A drop-down.
	 *
	 * @param string                    $field   Field name.
	 * @param array<int|string, string> $options Label by value.
	 * @param string                    $current Chosen value.
	 * @return void
	 */
	private function select( string $field, array $options, string $current ): void {
		printf( '<select id="oxyprofit-rule-%1$s" name="%1$s">', esc_attr( $field ) );

		foreach ( $options as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( (string) $value ),
				selected( (string) $value, $current, false ),
				esc_html( $label )
			);
		}

		echo '</select>';
	}

	/**
	 * A list of choices with "any" in front.
	 *
	 * A value that is no longer on offer — a payment plugin since removed —
	 * stays in the list, or saving the form would silently widen the rule.
	 *
	 * @param array<int|string, string> $options Label by value.
	 * @param string                    $current Chosen value.
	 * @return array<int|string, string>
	 */
	private function with_any( array $options, string $current ): array {
		if ( '' !== $current && ! isset( $options[ $current ] ) ) {
			$options = array( $current => $current ) + $options;
		}

		return array( '' => __( 'Any', 'oxyprofit-for-woocommerce' ) ) + $options;
	}

	/**
	 * A rule's cost, the way a price list would put it.
	 *
	 * @param FeeRule $rule The rule.
	 * @return string
	 */
	private function cost_in_words( FeeRule $rule ): string {
		$parts = array();

		if ( ! $rule->fixed->is_zero() ) {
			$parts[] = $rule->fixed->to_decimal_string() . ' ' . $rule->fixed->currency();
		}

		if ( 0 !== $rule->percentage_bp ) {
			$parts[] = sprintf(
				/* translators: 1: percentage, 2: what it is taken on. */
				__( '%1$s%% of %2$s', 'oxyprofit-for-woocommerce' ),
				$this->percentage( $rule->percentage_bp ),
				self::bases()[ $rule->base->value ]
			);
		}

		return implode( ' + ', $parts );
	}

	/**
	 * When a rule applies, in words.
	 *
	 * @param RuleConditions $conditions The rule's conditions.
	 * @return string
	 */
	private function conditions_in_words( RuleConditions $conditions ): string {
		$parts = array();
		$shown = 0;

		$known = array(
			array( $conditions->gateway, self::gateways() ),
			array( $conditions->shipping_method, self::shipping_methods() ),
			array( $conditions->country, self::countries() ),
		);

		foreach ( $known as [ $value, $names ] ) {
			if ( null !== $value ) {
				$parts[] = $names[ $value ] ?? $value;
				++$shown;
			}
		}

		$others = $conditions->specificity() - $shown;

		if ( $others > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of conditions. */
				_n( '%s more condition', '%s more conditions', $others, 'oxyprofit-for-woocommerce' ),
				number_format_i18n( $others )
			);
		}

		return array() === $parts ? __( 'every order', 'oxyprofit-for-woocommerce' ) : implode( ', ', $parts );
	}

	/**
	 * Basis points as a percentage, without padding zeros.
	 *
	 * @param int $basis_points Rate; 150 is 1.5%.
	 * @return string
	 */
	private function percentage( int $basis_points ): string {
		return rtrim( rtrim( sprintf( '%d.%02d', intdiv( $basis_points, 100 ), $basis_points % 100 ), '0' ), '.' );
	}

	/**
	 * The tab's address.
	 *
	 * @param array<string, int|string> $args Further query arguments.
	 * @return string
	 */
	private static function url( array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => Costs::SLUG,
					'tab'  => self::TAB,
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * The kinds of cost a rule can be. A chargeback is not one: nobody can
	 * predict it, and it arrives with the bank's own amount.
	 *
	 * @return array<string, string>
	 */
	private static function types(): array {
		return array(
			FeeType::GATEWAY->value     => __( 'Payment fee', 'oxyprofit-for-woocommerce' ),
			FeeType::SHIPPING->value    => __( 'Shipping cost', 'oxyprofit-for-woocommerce' ),
			FeeType::PACKAGING->value   => __( 'Packaging', 'oxyprofit-for-woocommerce' ),
			FeeType::FULFILLMENT->value => __( 'Fulfillment', 'oxyprofit-for-woocommerce' ),
			FeeType::MARKETPLACE->value => __( 'Marketplace fee', 'oxyprofit-for-woocommerce' ),
			FeeType::AFFILIATE->value   => __( 'Affiliate commission', 'oxyprofit-for-woocommerce' ),
			FeeType::OTHER->value       => __( 'Other cost', 'oxyprofit-for-woocommerce' ),
		);
	}

	/**
	 * What a percentage can be taken on.
	 *
	 * @return array<string, string>
	 */
	private static function bases(): array {
		return array(
			FeeBase::AMOUNT_PAID->value           => __( 'the amount paid, VAT included', 'oxyprofit-for-woocommerce' ),
			FeeBase::ORDER_TOTAL->value           => __( 'goods and shipping, without VAT', 'oxyprofit-for-woocommerce' ),
			FeeBase::PRODUCT_REVENUE_NET->value   => __( 'the goods after discounts, without VAT', 'oxyprofit-for-woocommerce' ),
			FeeBase::PRODUCT_REVENUE_GROSS->value => __( 'the goods before discounts, without VAT', 'oxyprofit-for-woocommerce' ),
		);
	}

	/**
	 * The shop's payment methods, the ones in use first.
	 *
	 * @return array<string, string>
	 */
	private static function gateways(): array {
		$in_use = array();
		$others = array();

		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			$title = wp_strip_all_tags( (string) $gateway->get_method_title() );
			$title = '' === $title ? (string) $gateway->id : $title;

			if ( 'yes' === $gateway->enabled ) {
				$in_use[ (string) $gateway->id ] = $title;
			} else {
				$others[ (string) $gateway->id ] = $title;
			}
		}

		return $in_use + $others;
	}

	/**
	 * The shipping methods WooCommerce knows.
	 *
	 * @return array<string, string>
	 */
	private static function shipping_methods(): array {
		$methods = array();

		foreach ( WC()->shipping()->load_shipping_methods() as $method ) {
			$title = wp_strip_all_tags( (string) $method->get_method_title() );

			$methods[ (string) $method->id ] = '' === $title ? (string) $method->id : $title;
		}

		return $methods;
	}

	/**
	 * Every country, by two letter code.
	 *
	 * @return array<string, string>
	 */
	private static function countries(): array {
		$names = array();

		foreach ( WC()->countries->get_countries() as $code => $name ) {
			$names[ (string) $code ] = html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' );
		}

		return $names;
	}
}
