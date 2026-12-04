<?php
/** Regression coverage for subject-email candidate validation and fallback order. */
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Validate every source without converting non-string values to addresses. */
class Test_Subject_Email_Validation extends Noptin_Regression_Test_Case {
	/** @return array Invalid values supplied by plugin objects, arguments, or filters. */
	public static function invalid_emails() {
		return array( array( null ), array( '' ), array( false ), array( true ), array( 123 ), array( array( 'valid@example.test' ) ), array( new stdClass() ), array( 'invalid' ), array( '[[subscriber.email]]' ) );
	}

	/**
	 * Invalid candidates must fall through rather than preempting valid sources.
	 * @dataProvider invalid_emails
	 * @param mixed $invalid Invalid email candidate.
	 */
	public function test_invalid_candidates_fall_through( $invalid ) {
		$trigger = new Hizzle\Noptin\Automation_Rules\Triggers\Date();
		$subject = new class {
			/** @var mixed Raw email. */
			public $email;
			/** @var mixed WordPress email. */
			public $user_email;
			/** @var mixed Native getter result. */
			public $native_email;
			/** @return mixed Native email candidate. */
			public function get_email() { return $this->native_email; }
		};
		$subject->email = $invalid;
		$subject->user_email = 'wordpress@example.test';
		$this->assertSame( 'wordpress@example.test', $trigger->get_subject_email( $subject, null, array() ) );
		$subject->user_email = $invalid;
		$subject->native_email = 'native@example.test';
		$this->assertSame( 'native@example.test', $trigger->get_subject_email( $subject, null, array() ) );
		$subject->native_email = $invalid;
		$this->assertSame( 'argument@example.test', $trigger->get_subject_email( $subject, null, array( 'email' => 'argument@example.test' ) ) );
		add_filter( 'noptin_automation_action_get_subject_email', static function () { return 'filter@example.test'; } );
		$this->assertSame( 'filter@example.test', $trigger->get_subject_email( $subject, null, array( 'email' => $invalid ) ) );
		add_filter( 'noptin_automation_action_get_subject_email', static function () use ( $invalid ) { return $invalid; }, 20 );
		$this->assertSame( '', $trigger->get_subject_email( $subject, null, array( 'email' => $invalid ) ) );
	}

	/** Validate parser output as well as its input, and retain valid candidate precedence. */
	public function test_resolved_email_is_validated() {
		$trigger = new Hizzle\Noptin\Automation_Rules\Triggers\Date();
		$tags = new Hizzle\Noptin\Automation_Rules\Smart_Tags( null, null );
		$tags->add_tag( 'fixture_email', array( 'replacement' => 'valid@example.test' ) );
		$args = array( 'email' => '[[fixture_email]]', 'smart_tags' => $tags );
		$this->assertSame( 'valid@example.test', $trigger->get_subject_email( null, null, $args ) );
		$this->assertSame( 'subject@example.test', $trigger->get_subject_email( 'subject@example.test', null, $args ) );
		$tags->add_tag( 'fixture_email', array( 'replacement' => '[[other_tag]]' ) );
		$this->assertSame( '', $trigger->get_subject_email( null, null, $args ) );
		$subject = (object) array( 'email' => 'first@example.test', 'user_email' => 'second@example.test' );
		$this->assertSame( 'first@example.test', $trigger->get_subject_email( $subject, null, $args ) );
	}
}
