<?php

namespace Hizzle\Noptin\Automation_Rules\Actions;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

use Hizzle\Noptin\Automation_Rules\Automation_Rule;

/**
 * Base actions class.
 *
 * @since 1.2.8
 */
abstract class Action extends \Hizzle\Noptin\Automation_Rules\Trigger_Action {

	/**
	 * @var bool
	 */
	public $is_action_or_trigger = 'action';

	/** @var bool Whether action settings should be resolved as data. */
	public $parse_action_settings = true;

	/** @var string Default parser method for replacement escaping. */
	public $action_settings_parser = 'replace_in_content';

	/** @var array Field-specific parser method overrides. */
	public $action_settings_parsers = array();

	/**
	 * Normalize legacy storage formats before resolving event data.
	 * @param array $settings Saved settings.
	 * @return array Structured settings.
	 */
	public function normalize_action_settings( $settings ) {
		return $settings;
	}

	/**
	 * Checks whether this trigger or action has settings for the add-new wizard.
	 *
	 * @since 3.4.6
	 * @return bool
	 */
	public function has_wizard_settings() {
		return true;
	}

	/**
	 * Groups rule action into a single string.
	 *
	 * @since 1.11.9
	 * @param array $meta
	 * @param Automation_Rule $rule
	 * @return string
	 */
	public function rule_action_meta( $meta, $rule ) {

		// Add delay.
		$delay = $rule->get_delay();

		if ( $delay > 0 ) {
			$meta[ __( 'Delay', 'newsletter-optin-box' ) ] = human_time_diff( time(), time() + $delay );
		}

		$meta = apply_filters( 'noptin_rule_action_meta_' . $this->get_id(), $meta, $rule, $this );
		$meta = apply_filters( 'noptin_rule_action_meta', $meta, $rule, $this );

		return $this->prepare_rule_meta( $meta, $rule );
	}

	/**
	 * Returns whether or not the action can run (dependancies are installed).
	 *
	 * @since 1.2.8
	 * @param mixed $subject The subject.
	 * @param Automation_Rule $rule The automation rule that triggered the action.
	 * @param array $args Extra arguments passed to the action.
	 * @return bool
	 */
	public function can_run( $subject, $rule, $args ) {
		return true;
	}

	/**
	 * (Maybe) run the action.
	 *
	 * @since 1.3.0
	 * @param mixed $subject The subject.
	 * @param Automation_Rule $rule
	 * @param array $args Extra arguments passed to the action.
	 * @throws \Exception
	 */
	public function maybe_run( $subject, $rule, $args ) {
		$previous                            = $rule->parse_action_settings_context;
		$rule->parse_action_settings_context = $this->parse_action_settings && isset( $args['smart_tags'] ) ? array(
			'parser'     => $args['smart_tags'],
			'method'     => $this->action_settings_parser,
			'methods'    => $this->action_settings_parsers,
			'normalizer' => array( $this, 'normalize_action_settings' ),
		) : null;

		try {
			return $this->execute_action( $subject, $rule, $args );
		} finally {
			$rule->parse_action_settings_context = $previous;
		}
	}

	/**
	 * Execute the action while its rule-local settings context is active.
	 * @param mixed $subject Event subject.
	 * @param Automation_Rule $rule Current rule.
	 * @param array $args Event arguments.
	 * @return mixed Action result.
	 */
	private function execute_action( $subject, $rule, $args ) {
		// Set the current email.
		$GLOBALS['current_noptin_rule']  = $rule->get_id();
		$GLOBALS['current_noptin_email'] = $this->get_subject_email( $subject, $rule, $args );

		// Ensure that we can run the action.
		if ( ! $this->can_run( $subject, $rule, $args ) ) {
			return false;
		}

		// Run the action.
		$result = $this->run( $subject, $rule, $args );

		// Record activity.
		$subject_email = $this->get_subject_email( $subject, $rule, $args );
		if ( is_email( $subject_email ) ) {
			$action  = $this->get_name();
			$trigger = $rule->get_trigger();
			$trigger = $trigger ? $trigger->get_name() : $rule->get_trigger_id();

			noptin_record_subscriber_activity(
				$subject_email,
				sprintf(
					// translators: %1 is the trigger, %2 is the action.
					'Excecuting automation rule, Trigger: %1$s, Action: %2$s.',
					'<code>' . esc_html( $trigger ) . '</code>',
					'<code>' . esc_html( $action ) . '</code>'
				) . ( is_wp_error( $result ) ? ' <span style="color: red;">' . $result->get_error_message() . '</span>' : '' )
			);
		}

		if ( is_wp_error( $result ) ) {
			throw new \Exception( esc_html( $result->get_error_message() ) );
		}

		// Update the run counts.
		$rule->set_times_run( $rule->get_times_run() + 1 );
		$rule->save();

		return $result;
	}

	/**
	 * Runs the action.
	 *
	 * @since 1.2.8
	 * @param mixed $subject The subject.
	 * @param Automation_Rule $rule The automation rule.
	 * @param array $args Extra arguments passed to the action.
	 * @return void|bool|WP_Error
	 */
	abstract public function run( $subject, $rule, $args );

	/**
	 * Checks if we should auto-run child rules.
	 *
	 * @return bool
	 */
	public function should_auto_run_child_rules() {
		return true;
	}

	/**
	 * The prefix used for the action's conditional logic.
	 *
	 * @return string
	 */
	public function run_if() {
		// translators: %s is a list of conditions.
		return __( 'Runs if %s', 'newsletter-optin-box' );
	}

	/**
	 * The prefix used for the action's conditional logic.
	 *
	 * @return string
	 */
	public function skip_if() {
		// translators: %s is a list of conditions.
		return __( 'Does not run if %s', 'newsletter-optin-box' );
	}

	/**
	 * Fired before deleting an automation rule.
	 *
	 * @param Automation_Rule $rule The automation rule.
	 */
	public function before_delete( $rule ) {
		// Override this method to perform actions before deleting an automation rule.
	}

	/**
	 * Returns the action's conditional logic skip tags.
	 *
	 * This will be executed per run instead of per rule.
	 *
	 * @since 1.11.0
	 * @param Automation_Rule $rule The rule to check for.
	 * @return array
	 */
	public function get_conditional_logic_skip_tags( $rule ) {
		return apply_filters( 'noptin_automation_rules_' . $this->get_id() . '_conditional_logic_skip_tags', array(), $rule, $this );
	}

	/**
	 * Prepares skipped rules.
	 *
	 * @since 1.11.0
	 * @param array $conditional_logic The conditional logic.
	 * @return void
	 */
	public function prepare_skipped_rules( $conditional_logic, $rule ) {
		do_action( 'noptin_automation_rules_' . $this->get_id() . '_prepare_skipped_rules', $conditional_logic, $rule, $this );
	}
}
