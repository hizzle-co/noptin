<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Conditions must compare business values consistently and reject invalid operands. */
class Test_Core_Conditional_Operators extends Noptin_Regression_Test_Case {
	/**
	 * Representative boundaries for every registered comparison family.
	 *
	 * @return array Current value, comparison value, operator, and expected result.
	 */
	public static function comparison_cases() {
		return array(
			'equal-normalized' => array( ' News ', 'news', 'is', true ),
			'different' => array( 'news', 'updates', 'is', false ),
			'equal-list-order' => array( 'blue, red', 'red,blue', 'is', true ),
			'list-different-size' => array( 'red,blue', 'red', 'is', false ),
			'not-equal-list-order' => array( 'blue, red', 'red,blue', 'is_not', false ),
			'not-equal-identical' => array( 'news', 'news', 'is_not', false ),
			'not-equal-different' => array( 'news', 'other', 'is_not', true ),
			'contains-substring' => array( 'newsletter updates', 'letter', 'contains', true ),
			'contains-list-item' => array( 'red,blue', 'blue', 'contains', true ),
			'contains-missing' => array( 'newsletter', 'weekly', 'contains', false ),
			'contains-empty' => array( 'newsletter', '', 'contains', false ),
			'not-contains-substring' => array( 'newsletter updates', 'letter', 'does_not_contain', false ),
			'not-contains-list-item' => array( 'red,blue', 'blue', 'does_not_contain', false ),
			'not-contains-missing' => array( 'newsletter', 'weekly', 'does_not_contain', true ),
			'not-contains-empty' => array( 'newsletter', '', 'does_not_contain', true ),
			'prefix' => array( 'hello world', 'hello', 'begins_with', true ),
			'prefix-not-middle' => array( 'hello world', 'world', 'begins_with', false ),
			'prefix-empty' => array( 'hello', '', 'begins_with', false ),
			'suffix' => array( 'hello world', 'world', 'ends_with', true ),
			'suffix-not-start' => array( 'hello world', 'hello', 'ends_with', false ),
			'suffix-empty' => array( 'hello', '', 'ends_with', false ),
			'unicode-suffix' => array( 'Café 東京', '東京', 'ends_with', true ),
			'empty-null' => array( null, '', 'is_empty', true ),
			'empty-whitespace' => array( '  ', '', 'is_empty', true ),
			'zero-is-present' => array( 0, '', 'is_empty', false ),
			'string-zero-is-present' => array( '0', '', 'is_not_empty', true ),
			'greater-decimal' => array( '2.5', '2.49', 'is_greater_than', true ),
			'greater-equal' => array( 2, 2, 'is_greater_than', false ),
			'less-negative' => array( '-2.5', '-2', 'is_less_than', true ),
			'less-equal' => array( 2, 2, 'is_less_than', false ),
			'non-number' => array( 'not-a-number', 5, 'is_less_than', false ),
			'invalid-number-bound' => array( 5, 'unknown', 'is_greater_than', false ),
			'between-lower-inclusive' => array( 1, '1,10', 'is_between', true ),
			'between-upper-inclusive' => array( 10, '1,10', 'is_between', true ),
			'between-outside' => array( 11, '1,10', 'is_between', false ),
			'between-single' => array( 2, '2', 'is_between', true ),
			'between-empty' => array( 0, '', 'is_between', false ),
			'between-invalid' => array( 5, 'missing,10', 'is_between', false ),
			'date-before' => array( '2032-01-01', '2032-01-02', 'is_before', true ),
			'date-after' => array( '2032-01-02', '2032-01-01', 'is_after', true ),
			'date-same' => array( '2032-01-01', '2032-01-01', 'is_before', false ),
			'date-invalid-current' => array( 'not-a-date', '2032-01-01', 'is_before', false ),
			'date-invalid-bound' => array( '2032-01-01', 'not-a-date', 'is_after', false ),
			'date-between-inclusive' => array( '2032-01-02', '2032-01-01,2032-01-02', 'is_date_between', true ),
			'date-between-empty' => array( '2032-01-01', '', 'is_date_between', false ),
			'array-operand' => array( array( 'a' ), 'a', 'is', false ),
			'object-operand' => array( (object) array( 'value' => 'a' ), 'a', 'is', false ),
			'unknown-operator' => array( 'a', 'a', 'unknown', false ),
		);
	}

	/**
	 * Compare values without warnings, implicit matches, or inconsistent negation.
	 *
	 * @dataProvider comparison_cases
	 * @param mixed  $current Current value.
	 * @param mixed  $expected Comparison value.
	 * @param string $operator Comparison operator.
	 * @param bool   $matches Expected match.
	 */
	public function test_comparison_boundaries( $current, $expected, $operator, $matches ) {
		$this->assertSame( $matches, noptin_is_conditional_logic_met( $current, $expected, $operator ) );
	}

	/** Negative operators must be exact complements for supported list and string values. */
	public function test_negative_comparisons_are_complements() {
		foreach ( array( array( 'red,blue', 'blue,red' ), array( 'newsletter', 'letter' ), array( 'news', '' ), array( '0', '0' ) ) as list( $current, $expected ) ) {
			$this->assertSame( ! noptin_is_conditional_logic_met( $current, $expected, 'is' ), noptin_is_conditional_logic_met( $current, $expected, 'is_not' ) );
			$this->assertSame( ! noptin_is_conditional_logic_met( $current, $expected, 'contains' ), noptin_is_conditional_logic_met( $current, $expected, 'does_not_contain' ) );
		}
	}
}
