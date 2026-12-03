<?php

namespace Hizzle\Noptin\Automation_Rules;

defined( 'ABSPATH' ) || exit;

/**
 * The automation rules DB schema class.
 */
class Schema {
	/**
	 * Loads the class.
	 *
	 */
	public static function init() {
		add_filter( 'noptin_db_schema', array( __CLASS__, 'add_to_schema' ) );
	}

	/**
	 * Adds the automation rules table to the schema.
	 *
	 * @param array $schema The database schema.
	 * @return array
	 */
	public static function add_to_schema( $schema ) {

		return array_merge(
			$schema,
			array(

				// Automation rules.
				'automation_rules' => array(
					'abilities_important_info' => array(
						'general' => array(
							'event_discovery'              => 'Before writing, call noptin/list-automation-events with include_locked=false, then noptin/get-automation-event-settings for each event. Use exact local IDs and settings, and exclude the automated-email-only email action.',
							'paths_and_loops'              => 'Direct-child limits are determined by action_id: path accepts any number of children, with a minimum of two, and every direct child must be path_branch. loop has exactly two direct children: the first step of the loop body and one loop_end. Every other action_id, explicitly including path_branch and loop_end, accepts zero or one direct child. Put conditions on each path_branch, not on the path container, whose conditions are skipped. Attach the first post-loop step beneath loop_end.',
							'tree_sequences'               => 'These limits apply recursively at every depth, including inside branches and loops. To create a sequence A then B then C, make B a child of A and C a child of B; do not give A two children. Additional loop-body steps descend from the first body step, not directly from loop. Additional post-loop steps form a chain descending from loop_end. A branch or loop-body chain can contain another path or loop, whose own direct-child limits then apply. Use each saved rule ID as its immediate child parent_id.',
							'tree_example'                 => "Illustrative tree (each action label means one valid discovered action_id, not a literal ID to submit):\npath\n|-- path_branch\n|   `-- action A\n|       `-- action B\n`-- path_branch\n    `-- loop\n        |-- first body action\n        |   `-- next body action\n        `-- loop_end\n            `-- action after loop\n                `-- next action after loop\nOnly path has an unrestricted number of direct children; loop has its two special children, and every remaining node in this example has at most one.",
							'merge_tags'                   => 'Call noptin/get-automation-merge-tags with type=automation_trigger and the root trigger ID. For a collection loop use type=collection and the collection ID; those tags apply only inside the loop body. Do not invent settings or merge-tag keys.',
							'conditions'                   => 'Set trigger_settings.conditional_logic to an object with enabled=true, type=all|any, action=allow|prevent, and a flat rules array. all means AND; any means OR. allow runs when that combined result matches; prevent runs when it does not match. Set enabled=false to disable conditions. Nested condition groups are not supported; use Paths branches for more complex logic.',
							'condition_fields'             => 'Each rule has type, condition, value, and optional full. type is the discovered merge-tag ID without [[ ]], not a data type or comparison operator. full is the complete left-hand expression; if omitted or empty it defaults to [[type]]. condition is an exact comparison ID. Always supply value, using an empty string for is_empty/is_not_empty, which ignore it. These fields belong inside each rules item, not directly inside conditional_logic.',
							'condition_comparisons'        => 'Supported condition IDs and their data types: ' . wp_json_encode( wp_list_pluck( noptin_get_conditional_logic_comparisons(), 'type' ) ) . '. any comparisons work with all data types. Otherwise match the discovered merge tag conditional_logic metadata (string by default). A composed text expression uses string comparisons. Use exact stored option values from the returned metadata, not their display labels; never invent operator IDs such as equals, gt, or in.',
							'condition_merge_tags'         => 'Both full (left-hand expression) and value (right-hand expression) expand merge tags before comparison. value may be literal text, a complete merge tag, or text containing multiple tags. Keep attributes and surrounding text in full/value, not type. For example, type=subscriber.first_name with full=[[subscriber.first_name]] [[subscriber.last_name]] compares the combined name. Use only tags returned for this trigger or the current loop scope; do not use loop-item tags outside that loop body.',
							'condition_values'             => 'Use scalar values, preferably strings. is_between expects a comma-separated numeric range such as "10,20"; is_date_between expects two comma-separated dates such as "2026-01-01,2026-12-31". Both ranges include their endpoints; is_greater_than/is_less_than and is_before/is_after are strict. Use YYYY-MM-DD dates or ISO timestamps with explicit offsets, without spaces inside range endpoints. Comparisons trim whitespace and ignore letter case. Emptiness uses PHP empty semantics, including "0". Avoid empty values with begins_with/ends_with; use is_empty instead.',
							'condition_example_allow'      => 'Example trigger_settings.conditional_logic for a subscriber trigger: {"enabled":true,"type":"all","action":"allow","rules":[{"type":"subscriber.status","condition":"is","value":"subscribed"},{"type":"subscriber.email","full":"[[subscriber.email]]","condition":"ends_with","value":"@example.com"}]}. This runs only when both rules match. Subscriber examples require those tags in the discovered trigger metadata; adapt IDs to the actual trigger.',
							'condition_example_prevent'    => 'Example trigger_settings.conditional_logic comparing merge tags on both sides and checking emptiness: {"enabled":true,"type":"any","action":"prevent","rules":[{"type":"subscriber.email","full":"[[subscriber.email]]","condition":"is","value":"[[site_admin_email]]"},{"type":"subscriber.email","condition":"is_empty","value":""}]}. This blocks the step if either rule matches.',
							'condition_example_expression' => 'Example individual rules item with composed text on both sides: {"type":"subscriber.first_name","full":"[[subscriber.first_name]] [[subscriber.last_name]]","condition":"is","value":"Ada [[subscriber.last_name]]"}. full controls the entire left-hand expression; type still identifies its first merge tag. This compares the rendered full name with Ada followed by the rendered last name.',
							'condition_example_ranges'     => 'Example trigger_settings.conditional_logic combining number and date ranges: {"enabled":true,"type":"all","action":"allow","rules":[{"type":"subscriber.total_emails_sent","condition":"is_between","value":"10,20"},{"type":"subscriber.date_created","condition":"is_date_between","value":"2026-01-01,2026-12-31"}]}. A date-only upper endpoint means midnight at the start of that date; use an explicit timestamp if the entire final day should be included.',
						),
						'create'  => array(
							'workflow_creation' => 'Create the root with parent_id=0 and status=false. Create children one at a time using the returned parent ID, repeating the root trigger_id and using priority for sibling order. Activate the root only after all steps succeed; leave incomplete workflows inactive.',
						),
						'update'  => array(
							'workflow_updates' => 'Supply one identifier and put changes in fields. Update parents before children, keep parent_id relationships acyclic, and preserve fields not being changed. Saving a parent mirrors its trigger and activation state to descendants. Validate all steps before activating the root.',
						),
					),
					'object'                   => '\Hizzle\Noptin\Automation_Rules\Automation_Rule',
					'singular_name'            => 'automation_rule',
					'props'                    => array(

						'id'               => array(
							'type'        => 'BIGINT',
							'length'      => 20,
							'nullable'    => false,
							'extra'       => 'AUTO_INCREMENT',
							'description' => 'Unique identifier for this resource.',
						),

						'action_id'        => array(
							'type'        => 'VARCHAR',
							'length'      => 200,
							'description' => 'The action ID.',
							'nullable'    => false,
						),

						'action_settings'  => array(
							'type'              => 'TEXT',
							'description'       => 'Action settings JSON',
							'extra_rest_schema' => array(
								'type' => array( 'object', 'array', 'null', 'string' ),
							),
						),

						'trigger_id'       => array(
							'type'        => 'VARCHAR',
							'length'      => 200,
							'description' => 'The trigger ID.',
							'nullable'    => false,
						),

						'trigger_settings' => array(
							'type'              => 'TEXT',
							'description'       => 'Trigger settings JSON',
							'extra_rest_schema' => array(
								'type' => array( 'object', 'array', 'null', 'string' ),
							),
						),

						'status'           => array(
							'type'        => 'TINYINT',
							'length'      => 1,
							'nullable'    => false,
							'default'     => 1, // 1 === active, 0 === inactive.
							'description' => 'The rule status',
						),

						'times_run'        => array(
							'type'        => 'BIGINT',
							'length'      => 20,
							'nullable'    => false,
							'default'     => 0,
							'readonly'    => true,
							'description' => 'The number of times this rule has run.',
						),

						'delay'            => array(
							'type'        => 'BIGINT',
							'length'      => 20,
							'default'     => 0,
							'description' => 'The number of seconds to wait before firing the action.',
						),

						'scheduled_count'  => array(
							'type'        => 'BIGINT',
							'description' => 'The number of pending tasks in the workflow.',
							'is_dynamic'  => true,
							'readonly'    => true,
						),

						'created_at'       => array(
							'type'        => 'DATETIME',
							'nullable'    => false,
							'readonly'    => true,
							'description' => 'The date this rule was created.',
						),

						'updated_at'       => array(
							'type'        => 'DATETIME',
							'nullable'    => false,
							'readonly'    => true,
							'description' => 'The date this rule was last modified.',
						),

						'workflow_name'    => array(
							'type'        => 'VARCHAR',
							'length'      => 200,
							'description' => 'The workflow name.',
						),

						'parent_id'        => array(
							'type'        => 'BIGINT',
							'length'      => 20,
							'default'     => 0,
							'description' => 'The parent rule ID. Defaults to 0. If set, this rule fires after the parent rule fires.',
						),

						'priority'         => array(
							'type'        => 'BIGINT',
							'length'      => 20,
							'default'     => 0,
							'description' => 'The execution priority. Lower values run first.',
						),

						'edit_url'         => array(
							'type'        => 'TEXT',
							'description' => "The rule\'s edit URL.",
							'is_dynamic'  => true,
							'readonly'    => true,
						),

						'workflow_tree'    => array(
							'type'        => 'TEXT',
							'description' => "The rule\'s workflow tree.",
							'is_dynamic'  => true,
							'readonly'    => true,
						),

						'trigger_info'     => array(
							'type'        => 'TEXT',
							'description' => "The rule\'s trigger info.",
							'is_dynamic'  => true,
							'readonly'    => true,
						),

						'action_info'      => array(
							'type'        => 'TEXT',
							'description' => "The rule\'s action info.",
							'is_dynamic'  => true,
							'readonly'    => true,
						),

						'metadata'         => array(
							'type'        => 'TEXT',
							'description' => 'A key value array of additional metadata about this rule',
						),
					),

					'keys'                     => array(
						'primary'    => array( 'id' ),
						'action_id'  => array( 'action_id' ),
						'trigger_id' => array( 'trigger_id' ),
						'parent_id'  => array( 'parent_id' ),
						'priority'   => array( 'priority' ),
					),
				),
			)
		);
	}
}
