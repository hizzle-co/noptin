<?php

/**
 * Store API: Queries a collection of data.
 *
 * @since   1.0.0
 * @package Hizzle\Store
 */

namespace Hizzle\Store;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Queries a collection of data.
 *
 * @since 1.0.0
 */
class Query {

	/**
	 * The collection name.
	 *
	 * @var string
	 */
	protected $collection_name;

	/**
	 * Query vars, after parsing
	 *
	 * @since 1.0.0
	 * @var array
	 */
	public $query_vars = array();

	/**
	 * The result of an aggregate query.
	 *
	 * @since 1.0.0
	 * @var int|float|array
	 */
	protected $aggregate = null;

	/**
	 * List of found object ids
	 *
	 * @since 1.0.0
	 * @var array
	 */
	protected $results;

	/**
	 * Total number of found records for the current query
	 *
	 * @since 1.0.0
	 * @var int
	 */
	protected $total_results;

	/**
	 * The field to count.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public $count_field;

	/**
	 * The SQL query used to fetch matching records.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public $request;

	/**
	 * Known fields.
	 *
	 * @since 1.0.0
	 * @var array
	 */
	protected $known_fields;

	// SQL clauses

	/**
	 * Contains the 'FIELDS' sql clause
	 *
	 * @since 1.0.0
	 * @var string|string[]
	 */
	public $query_fields;

	/**
	 * Contains the 'FROM' sql clause
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public $query_from;

	/**
	 * Contains the 'LEFT|Inner JOIN' sql clause
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public $query_join;

	/**
	 * Contains the 'WHERE' sql clause
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public $query_where;

	/**
	 * Contains the 'GROUP BY' sql clause
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public $query_groupby;

	/**
	 * Contains the 'ORDER BY' sql clause
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public $query_orderby;

	/**
	 * Contains the 'LIMIT' sql clause
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public $query_limit;

	/**
	 * Class constructor.
	 *
	 * @param string $collection_name The collection name.
	 * @param array  $query The actual query.
	 */
	public function __construct( $collection_name, $query = array() ) {

		$this->collection_name = $collection_name;

		// Prepare the query.
		$this->prepare_query( $query );

		// If any JOINs are LEFT JOINs, then all JOINs should be LEFT.
		if ( false !== strpos( $this->query_join, 'LEFT JOIN' ) ) {
			$this->query_join = str_replace( 'INNER JOIN', 'LEFT JOIN', $this->query_join );
		}

		// Run the query.
		if ( ! empty( $this->query_vars['aggregate'] ) ) {
			$this->query_aggregate();
		} else {
			$this->query_results();
		}
	}

	/**
	 * Retreives a query var.
	 *
	 * @param string $query_var The query var to retreive.
	 */
	public function get( $query_var ) {
		return isset( $this->query_vars[ $query_var ] ) ? $this->query_vars[ $query_var ] : null;
	}

	/**
	 * Sets a query var.
	 *
	 * @param string $query_var The query var to set.
	 * @param mixed  $value The value to set.
	 */
	public function set( $query_var, $value ) {
		$this->query_vars[ $query_var ] = $value;
	}

	/**
	 * Retrieves the collection.
	 *
	 * @return Collection
	 */
	public function get_collection() {
		return Collection::instance( $this->collection_name );
	}

	/**
	 * Retrieves a joined collection.
	 *
	 * @param string $join
	 * @return Collection
	 */
	public function get_joined_collection( $join ) {
		$collection = $this->get_collection();

		// Throw error if not supported.
		if ( ! isset( $collection->joins[ $join ] ) ) {
			throw new Store_Exception(
				'query_invalid_join',
				sprintf( 'Invalid join requested: %s.', esc_html( $join ) )
			);
		}

		return Collection::instance( $collection->joins[ $join ]['collection'] );
	}

	/**
	 * Prepare the query variables.
	 *
	 * Open https://yourwebsite.com/wp-json/$namespace/v1/$collection/ to see the allowed query parameters.
	 *
	 * @since 1.0.0
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 */
	public function prepare_query( $query = array() ) {
		global $wpdb;

		$collection        = $this->get_collection();
		$this->query_limit = '';
		$this->query_join  = '';
		$this->query_vars  = $this->fill_query_vars( $query );

		// Prepare known fields.
		$this->prepare_known_fields();

		if ( ! empty( $this->query_vars['fields'] ) && 'all' !== $this->query_vars['fields'] ) {
			$this->query_vars['fields'] = wp_parse_list( $this->query_vars['fields'] );
		}

		// Fires before preparing the query.
		do_action( $collection->hook_prefix( 'before_prepare_query' ), $this );

		// Ensure that query vars are filled after running actions.
		$qv        =& $this->query_vars;
		$qv        = $this->fill_query_vars( $qv );
		$table     = $collection->get_db_table_name();
		$aggregate = ! empty( $qv['aggregate'] );

		// Prepare the query FROM.
		$this->query_from    = $wpdb->prepare( 'FROM %i', $table );
		$this->query_orderby = '';
		$this->query_groupby = '';

		// Prepare joins.
		if ( $collection->is_cpt() ) {
			$this->query_join .= $wpdb->prepare( ' INNER JOIN %i ON %i.%i = %i.%i', $wpdb->posts, $table, 'id', $wpdb->posts, 'ID' );
		}

		// Prepare query fields.
		if ( $aggregate ) {
			// Prepare custom joins from collection configuration.
			if ( ! empty( $qv['join'] ) ) {
				$this->prepare_collection_joins( $qv );
			}

			$this->prepare_aggregate_query( $qv );
		} else {
			$this->prepare_fields( $qv, $table );
		}

		// Prepare where query.
		$this->prepare_where_query( $qv, $table );

		// Prepare meta query. After WHERE and JOINs have been prepared.
		$this->prepare_meta_query( $qv );

		// Sorting.
		if ( ! empty( $query['orderby'] ) ) {
			$this->prepare_orderby_query( $qv );
		}

		// limit.
		if ( isset( $qv['per_page'] ) && (int) $qv['per_page'] > 0 ) {
			if ( $qv['offset'] ) {
				$this->query_limit = $wpdb->prepare( 'LIMIT %d, %d', $qv['offset'], $qv['per_page'] );
			} else {
				$this->query_limit = $wpdb->prepare( 'LIMIT %d, %d', $qv['per_page'] * ( $qv['page'] - 1 ), $qv['per_page'] );
			}
		}

		// Fires after preparing the query.
		do_action_ref_array( $collection->hook_prefix( 'after_prepare_query' ), array( &$this ) );
	}

	/**
	 * Prepares JOIN clauses from collection configuration.
	 *
	 * @since 1.0.0
	 * @param array  $qv The query vars.
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 */
	protected function prepare_collection_joins( $qv ) {
		global $wpdb;

		$collection = $this->get_collection();

		// Loop through all requested joins.
		foreach ( wp_parse_list( $qv['join'] ) as $requested_join ) {

			// Prepare the collection.
			$related_collection = $this->get_joined_collection( $requested_join );

			$related_table = $related_collection->get_db_table_name();
			$join_config   = $collection->joins[ $requested_join ];
			$join_type     = strtoupper( $join_config['type'] ?? 'INNER' );

			// Validate join type.
			if ( ! in_array( $join_type, array( 'INNER', 'LEFT', 'RIGHT' ), true ) ) {
				$join_type = 'INNER';
			}

			// Determine the local field.
			$local_key = $this->prefix_field( $join_config['on'] ?? '' );

			if ( empty( $local_key ) ) {
				throw new Store_Exception( 'query_invalid_field', 'Invalid local key field in JOIN config.' );
			}

			// Determine the foreign field.
			$foreign_key = ! empty( $join_config['foreign_key'] ) ? $join_config['foreign_key'] : 'id';
			$foreign_key = $this->prefix_field( "{$requested_join}.$foreign_key" );

			if ( empty( $foreign_key ) ) {
				throw new Store_Exception( 'query_invalid_field', 'Invalid foreign key field in JOIN config.' );
			}

			// Build the join clause.
			$this->query_join .= " $join_type" . $wpdb->prepare( ' JOIN %i AS %i', $related_table, $requested_join );
			$this->query_join .= " ON $local_key = $foreign_key";
		}
	}

	/**
	 * @param array $qv The query vars.
	 */
	private function get_mysql_timezone_offset( $qv ) {
		$offset = get_option( 'gmt_offset', 0 );

		if ( isset( $qv['hizzle_timezone_offset'] ) ) {
			$offset = floatval( $qv['hizzle_timezone_offset'] );
		} else {
			// Ensure offset is a float in minutes
			$offset = floatval( $offset ) * 60;
		}

		if ( 0 > $offset ) {
			$offset = abs( $offset );
			return "DATE_SUB(%s, INTERVAL $offset MINUTE)";
		}

		if ( 0 < $offset ) {
			$offset = abs( $offset );
			return "DATE_ADD(%s, INTERVAL $offset MINUTE)";
		}

		// If zero offset, return UTC
		return '%s';
	}

	/**
	 * Validate and quote an aggregate result identifier.
	 *
	 * SQL string escaping does not protect identifiers or unquoted aliases.
	 * Quote the complete alias with %i; dots and punctuation are literal name characters, not SQL.
	 *
	 * @param string $identifier Result column name.
	 * @return string Quoted SQL identifier.
	 * @throws Store_Exception When the result name is empty, contains NUL, or is not a string.
	 */
	protected function prepare_aggregate_identifier( $identifier ) {
		global $wpdb;

		if ( ! is_string( $identifier ) || '' === $identifier || false !== strpos( $identifier, "\0" ) ) {
			throw new Store_Exception( 'query_invalid_alias', 'Invalid aggregate result alias.' );
		}

		return $wpdb->prepare( '%i', $identifier );
	}

	/**
	 * Aggregates field data clauses.
	 *
	 * @since 1.0.0
	 * @param array $qv The query vars.
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 */
	protected function prepare_aggregate_query( $qv ) {
		$aggregate_fields   = $qv['aggregate'];
		$this->query_fields = array();

		// Prepare aggregate fields.
		foreach ( $aggregate_fields as $field => $aggregate ) {
			if ( ! is_array( $aggregate ) ) {
				$aggregate = wp_parse_list( $aggregate );
			}

			// Handle CASE expressions
			if ( is_array( $aggregate ) && isset( $aggregate['case'] ) ) {
				$case_field = $this->prefix_field( $aggregate['case']['field'] );
				if ( empty( $case_field ) ) {
					throw new Store_Exception( 'query_invalid_field', 'Invalid case field.' );
				}

				$case_sql = "CASE $case_field";
				foreach ( $aggregate['case']['when'] as $when => $then ) {
					$when      = esc_sql( $when );
					$then_sql  = $this->prepare_case_then( $then );
					$case_sql .= " WHEN '$when' THEN $then_sql";
				}

				if ( isset( $aggregate['case']['else'] ) ) {
					$else_sql  = $this->prepare_case_then( $aggregate['case']['else'] );
					$case_sql .= " ELSE $else_sql";
				}

				$case_sql .= ' END';

				// Handle optional aggregate function wrapper
				if ( isset( $aggregate['function'] ) ) {
					$agg_function = strtoupper( $aggregate['function'] );
					if ( ! in_array( $agg_function, array( 'AVG', 'COUNT', 'MAX', 'MIN', 'SUM' ), true ) ) {
						throw new Store_Exception( 'query_invalid_function', 'Invalid aggregate function.' );
					}
					$case_sql = "$agg_function($case_sql)";
				}

				// Handle optional math operations
				if ( isset( $aggregate['math'] ) ) {
					$math_op  = $this->prepare_math_expression( $aggregate['math'] );
					$case_sql = "($case_sql $math_op)";
				}

				$this->query_fields[] = "$case_sql AS " . $this->prepare_aggregate_identifier( $field );
				continue;
			}

			// Ensure the field is supported.
			$table_field = $this->prefix_field( $field );

			if ( empty( $table_field ) ) {
				throw new Store_Exception( 'query_invalid_field', 'Invalid aggregate field.' );
			}

			// Preserve the existing underscore-separated default result names for joined fields.
			$field = str_replace( '.', '_', $field );

			foreach ( array_filter( $aggregate ) as $function ) {
				$distinct = false;

				if ( is_array( $function ) ) {
					if ( ! isset( $function['function'] ) ) {
						throw new Store_Exception( 'query_invalid_function', 'Invalid aggregate function configuration.' );
					}

					$as          = isset( $function['as'] ) ? $function['as'] : strtolower( $function['function'] ) . '_' . $field;
					$query_field = isset( $function['expression'] ) ? $this->prepare_math_expression( $function['expression'], $field ) : $table_field;
					$distinct    = ! empty( $function['distinct'] );
					$function    = $function['function'];
				} else {
					$as          = strtolower( $function ) . '_' . $field;
					$query_field = $table_field;
				}

				// Ensure the function is supported.
				$function_upper = strtoupper( $function );
				if ( ! in_array( $function_upper, array( 'AVG', 'COUNT', 'MAX', 'MIN', 'SUM' ), true ) ) {
					throw new Store_Exception( 'query_invalid_function', 'Invalid aggregate function.' );
				}

				$as = $this->prepare_aggregate_identifier( $as );

				if ( $distinct ) {
					$this->query_fields[] = "$function_upper(DISTINCT $query_field) AS $as";
				} else {
					$this->query_fields[] = "$function_upper($query_field) AS $as";
				}
			}
		}

		// Prepare groupby fields.
		$timezone_offset = $this->get_mysql_timezone_offset( $qv );
		if ( ! empty( $qv['groupby'] ) ) {
			foreach ( wp_parse_list( $qv['groupby'] ) as $index => $field ) {
				$cast = false;

				// Check if $index is a string and different from $field
				if ( is_string( $index ) && $index !== $field ) {
					$cast  = $field;
					$field = $index;
				}

				// Ensure the field is supported.
				$table_field = $this->prefix_field( $field );
				if ( empty( $table_field ) ) {
					throw new Store_Exception(
						'query_invalid_field',
						sprintf( 'Invalid group by field: %s', esc_html( $field ) )
					);
				}

				// Preserve the existing underscore-separated default result names for joined fields.
				$field = str_replace( '.', '_', $field );

				// Handle casting and timezone conversion
				if ( $cast ) {
					// Append cast_ prefix to avoid confusion
					$field = 'cast_' . $field;

					// Group by date parts with timezone conversion.
					$local_time_table_field = sprintf( $timezone_offset, $table_field );
					switch ( $cast ) {
						case 'hour':
							$table_field = "DATE_FORMAT($local_time_table_field, '%Y-%m-%d %H:00:00')";
							break;
						case 'day':
							$table_field = "DATE($local_time_table_field)";
							break;
						case 'week':
							// Normalize the date to the Monday of the same week
							// WEEKDAY($local_time_table_field) returns a number from 0 to 6, where Monday is 0 and Sunday is 6.
							// This tells us how many days have passed since Monday for that date.
							// DATE_SUB($local_time_table_field, INTERVAL WEEKDAY($local_time_table_field) DAY) subtracts that many days from the original date.
							// The result is the Monday of the week that $local_time_table_field falls in.
							// DATE(...) then strips off any time component and returns just the date.
							$table_field = "DATE(DATE_SUB($local_time_table_field, INTERVAL WEEKDAY($local_time_table_field) DAY))";
							break;
						case 'month':
							$table_field = "DATE_FORMAT($local_time_table_field, '%Y-%m-01')";
							break;
						case 'year':
							$table_field = "DATE_FORMAT($local_time_table_field, '%Y-01-01')";
							break;
						case 'day_of_week':
							// WEEKDAY(date) returns an integer from 0 to 6, where:
							// 0 === Monday and 6 === Sunday
							$table_field = "WEEKDAY($local_time_table_field)";
							break;
						default:
							// Non-date map values are custom result aliases, not SQL.
							$field = $cast;
							break;
					}
				}

				$field = $this->prepare_aggregate_identifier( $field );

				$this->query_groupby .= ', ' . $field;
				$this->query_fields[] = $table_field . ' AS ' . $field;
			}

			$this->query_groupby = 'GROUP BY ' . ltrim( $this->query_groupby, ',' );
		}

		// Add extra fields.
		if ( ! empty( $qv['extra_fields'] ) ) {
			foreach ( wp_parse_list( $qv['extra_fields'] ) as $field ) {

				// Ensure the field is supported.
				$table_field = $this->prefix_field( $field );
				if ( empty( $table_field ) ) {
					throw new Store_Exception( 'query_invalid_field', 'Invalid extra field.' );
				}

				// Skip if the extra field is already included in the query fields (e.g. as a groupby field).
				if ( in_array( $table_field . ' AS `' . $field . '`', $this->query_fields, true ) ) {
					continue;
				}

				// Bypass MySQL ONLY_FULL_GROUP_BY mode by selecting any value for non-aggregated fields that are not in the GROUP BY clause.
				// ANY_VALUE is not supported in all MySQL versions, so we use MIN.
				$this->query_fields[] = sprintf( 'MIN(%s) as %s', $table_field, $this->prepare_aggregate_identifier( str_replace( '.', '_', $field ) ) );
			}
		}

		// Abort if no fields were aggregated.
		if ( empty( $this->query_fields ) ) {
			throw new Store_Exception( 'query_missing_aggregate_fields', 'Missing aggregate fields.' );
		}

		$this->query_fields = implode( ', ', array_unique( (array) $this->query_fields ) );
	}

	/**
	 * Prepares the THEN/ELSE part of a CASE expression
	 *
	 * @param array $then The THEN configuration
	 * @return string
	 */
	protected function prepare_case_then( $then ) {
		if ( ! is_array( $then ) ) {
			return esc_sql( (float) $then );
		}

		$field = $this->prefix_field( $then['field'] );
		if ( empty( $field ) ) {
			throw new Store_Exception( 'query_invalid_field', 'Invalid field in CASE expression.' );
		}

		if ( empty( $then['value'] ) ) {
			return $field;
		}

		// Split the math expression into parts
		$expression = $this->prepare_math_expression( $then['value'], $field );
		return "($expression)";
	}

	/**
	 * Prepares a math expression string
	 *
	 * @param string $expression The math expression with placeholders
	 * @param string $field The field name to use in place of {field}
	 * @return string
	 */
	protected function prepare_math_expression( $expression, $field = '' ) {
		// Replace {field} with the actual field name if provided.
		if ( ! empty( $field ) ) {
			$expression = str_replace( '{field}', $field, $expression );
		}

		// Handle parentheses by processing inner expressions first
		while ( preg_match( '/\(([^()]+)\)/', $expression, $matches ) ) {
			$inner_result = $this->process_simple_expression( $matches[1] );
			$expression   = str_replace( $matches[0], $inner_result, $expression );
		}

		// Process the remaining expression
		return $this->process_simple_expression( $expression );
	}

	/**
	 * Processes a simple math expression without parentheses
	 *
	 * @param string $expression The simple math expression
	 * @return string
	 */
	protected function process_simple_expression( $expression ) {
		// Enhanced regex to handle operators, negative numbers, decimals, and functions
		$pattern = '/([+\-*\/])|(\w+\s*\()|(\))|(-?\d*\.?\d+)|([a-zA-Z_][a-zA-Z0-9_]*)/';

		preg_match_all( $pattern, $expression, $matches, PREG_OFFSET_CAPTURE );

		$processed_parts = array();
		$i               = 0;
		$total           = count( $matches[0] );

		while ( $i < $total ) {
			$match = $matches[0][ $i ][0];
			$match = trim( $match );
			++$i;

			if ( empty( $match ) ) {
				continue;
			}

			// Operators
			if ( preg_match( '/^[+\-*\/]$/', $match ) ) {
				$processed_parts[] = $match;
				continue;
			}

			// SQL Functions (e.g., ABS, ROUND, etc.)
			if ( preg_match( '/^(\w+)\s*\($/', $match ) ) {
				$function = trim( str_replace( '(', '', $match ) );

				// Validate allowed functions
				$allowed_functions = array( 'ABS', 'ROUND', 'CEIL', 'FLOOR', 'SQRT', 'POW' );
				if ( ! in_array( strtoupper( $function ), $allowed_functions, true ) ) {
					throw new Store_Exception( 'query_invalid_function', 'Invalid function in math expression.' );
				}

				$processed_parts[] = strtoupper( $function ) . '(';
				continue;
			}

			// Closing parenthesis
			if ( ')' === $match ) {
				$processed_parts[] = ')';
				continue;
			}

			// Numbers (including negative and decimals)
			if ( is_numeric( $match ) ) {
				$processed_parts[] = esc_sql( (float) $match );
				continue;
			}

			// Field references
			if ( preg_match( '/^[a-zA-Z_][a-zA-Z0-9_]*$/', $match ) ) {
				$prefixed_field = $this->prefix_field( $match );

				if ( empty( $prefixed_field ) ) {
					throw new Store_Exception( 'query_invalid_field', 'Invalid field in math expression: ' . esc_html( $match ) );
				}

				$processed_parts[] = $prefixed_field;
				continue;
			}

			// If we get here, it's an unrecognized token
			throw new Store_Exception( 'query_invalid_expression', 'Invalid token in math expression: ' . esc_html( $match ) );
		}

		return implode( ' ', $processed_parts );
	}

	/**
	 * Prepares the fields for the query.
	 *
	 * @since 1.0.0
	 * @param array $qv The query vars.
	 * @param string $table The table name.
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 */
	protected function prepare_fields( $qv, $table ) {
		global $wpdb;

		$table_id = $wpdb->prepare( '%i.%i', $table, 'id' );

		if ( ! empty( $qv['count_only'] ) ) {
			$this->query_fields = "DISTINCT COUNT($table_id)";
			return;
		}

		// Check if we need to count the total number of items.
		if ( ! empty( $qv['count_total'] ) ) {
			$this->count_field = "DISTINCT COUNT($table_id)";
		}

		if ( is_array( $qv['fields'] ) ) {
			$query_fields = array();
			foreach ( $qv['fields'] as $field ) {
				$table_field = $this->prefix_field( $field );

				if ( empty( $table_field ) ) {
					throw new Store_Exception( 'query_invalid_field', sprintf( 'Invalid field %s.', esc_html( $field ) ) );
				}
				$query_fields[] = $table_field;
			}

			$query_fields       = array_unique( $query_fields );
			$this->query_fields = implode( ',', $query_fields );

			if ( 1 === count( $query_fields ) ) {
				$this->query_fields = 'DISTINCT ' . $this->query_fields;
			}
		} elseif ( 'all' === $qv['fields'] ) {
			$this->query_fields = $wpdb->prepare( '%i', $table ) . '.*';
		} else {
			$this->query_fields = "DISTINCT $table_id";
		}
	}

	/**
	 * Prepares the meta query.
	 *
	 * @since 1.0.0
	 * @param array $qv The query vars.
	 */
	protected function prepare_meta_query( $qv ) {
		global $wpdb;

		// Abort if the collection does not support meta fields.
		if ( empty( $this->known_fields['meta'] ) && empty( $qv['meta_query'] ) ) {
			return;
		}

		$collection = $this->get_collection();
		$meta_query = empty( $qv['meta_query'] ) ? array() : $qv['meta_query'];
		$table      = $collection->get_db_table_name();
		$meta_table = $collection->get_meta_table_name();
		$id_col     = $collection->get_meta_type() . '_id';
		$not_exists = array();

		foreach ( $collection->get_props() as $prop ) {
			if ( ! $prop->is_meta_key ) {
				continue;
			}

			$meta_field = $prop->name;

			// Check if this is a multi-value field.
			if ( $prop->is_meta_key_multiple && isset( $qv[ "{$meta_field}_not" ] ) ) {
				$value = $qv[ "{$meta_field}_not" ];

				if ( empty( $value ) && ! is_numeric( $value ) ) {
					continue;
				}

				if ( is_array( $value ) && 1 < count( $value ) ) {
					$value = "'" . implode( "','", array_map( 'esc_sql', $value ) ) . "'";
					$where = "IN ( $value )";
				} else {
					$value = is_array( $value ) ? $value[0] : $value;
					$where = "= '" . esc_sql( $value ) . "'";
				}

				$not_exists[] = $wpdb->prepare(
					"( %i = %s AND %i $where )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					'meta_key',
					$meta_field,
					'meta_value'
				);
			}

			// = or IN.
			if ( isset( $qv[ $meta_field ] ) ) {
				$value        = is_array( $qv[ $meta_field ] ) && 1 === count( $qv[ $meta_field ] ) ? $qv[ $meta_field ][0] : $qv[ $meta_field ];
				$meta_query[] = array(
					'key'     => $meta_field,
					'value'   => $value,
					'compare' => is_array( $value ) ? 'IN' : '=',
				);
			}

			// != or NOT IN.
			if ( isset( $qv[ "{$meta_field}_not" ] ) && ! $prop->is_meta_key_multiple ) {
				$value        = is_array( $qv[ "{$meta_field}_not" ] ) && 1 === count( $qv[ "{$meta_field}_not" ] ) ? $qv[ "{$meta_field}_not" ][0] : $qv[ "{$meta_field}_not" ];
				$meta_query[] = array(
					'key'     => $meta_field,
					'value'   => $value,
					'compare' => is_array( $value ) ? 'NOT IN' : '!=',
				);
			}
		}

		if ( ! empty( $not_exists ) ) {
			$table_id      = $wpdb->prepare( '%i.%i', $table, 'id' );
			$meta_table_id = $wpdb->prepare( '%i.%i', $meta_table, $id_col );
			$meta_table    = $wpdb->prepare( '%i', $meta_table );
			$id_col        = $wpdb->prepare( '%i', $id_col );

			if ( 1 === count( $not_exists ) ) {
				$select             = current( $not_exists );
				$this->query_where .= " AND $table_id NOT IN ( SELECT DISTINCT $id_col FROM $meta_table WHERE $select )";
			} else {
				$select             = implode( ' OR ', $not_exists );
				$this->query_where .= " AND NOT EXISTS ( SELECT 1 FROM $meta_table WHERE $meta_table_id = $table_id AND ( $select ) )";
			}
		}

		if ( empty( $meta_query ) ) {
			return;
		}

		// WordPress query builders expect raw registered names and own their SQL generation.
		$meta_query = new \WP_Meta_Query( $meta_query );
		$meta_type  = $collection->get_meta_type();
		$table      = $collection->is_cpt() ? $wpdb->posts : $collection->get_db_table_name();
		$id_prop    = $collection->is_cpt() ? 'ID' : 'id';

		if ( ! empty( $meta_query->queries ) ) {
			$clauses = $meta_query->get_sql( $meta_type, $table, $id_prop, $this );

			if ( empty( $clauses ) ) {
				return;
			}

			$this->query_join  .= $clauses['join'];
			$this->query_where .= $clauses['where'];
			$distinct           = false !== strpos( $clauses['where'], 'IN (' );

			if ( ( $distinct || $meta_query->has_or_relation() ) && false === strpos( $this->query_fields, 'DISTINCT' ) ) {
				$this->query_fields = 'DISTINCT ' . $this->query_fields;
			}
		}
	}

	/**
	 * Prepares the WHERE query.
	 *
	 * @since 1.0.0
	 * @param array $qv The query vars.
	 * @param string $table The table name.
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 */
	public function prepare_where_query( $qv, $table ) {
		global $wpdb;

		$this->query_where = 'WHERE 1=1';

		$collection = $this->get_collection();
		$all_fields = array_merge( $this->known_fields['main'], $this->known_fields['post'] );

		// Fix email filter not working.
		$primary = 'id';

		if ( in_array( 'email', $all_fields, true ) ) {
			$primary = 'email';
		} elseif ( in_array( 'name', $all_fields, true ) ) {
			$primary = 'name';
		}

		// Table fields.
		foreach ( $all_fields as $key ) {
			$field_name = $this->prefix_field( $key );
			$field      = $collection->get_prop( $key );
			$data_type  = $field->get_data_type();

			// Explicit null checks also work with REST query strings.
			$null_check = isset( $qv[ "{$key}_is_null" ] ) ? $qv[ "{$key}_is_null" ] : null;
			if ( $field->nullable && is_bool( $null_check ) ) {
				$this->query_where .= $null_check ? " AND $field_name IS NULL" : " AND $field_name IS NOT NULL";
			}

			// = or IN.
			if ( array_key_exists( $key, $qv ) && 'any' !== $qv[ $key ] ) {
				if ( 'id' === $key || $primary === $key || ( isset( $collection->keys['unique'] ) && in_array( $key, (array) $collection->keys['unique'], true ) ) ) {
					if ( is_string( $qv[ $key ] ) ) {
						$qv[ $key ] = noptin_parse_list( $qv[ $key ], true );
					}
				}

				if ( is_null( $qv[ $key ] ) || 'null' === $qv[ $key ] ) {
					$this->query_where .= " AND $field_name IS NULL";
				} elseif ( is_array( $qv[ $key ] ) ) {
					if ( $field->is_date_time() ) {
						foreach ( $qv[ $key ] as &$date ) {
							$date = $this->date_to_gmt( $date, $field );
						}
						unset( $date );
					}
					$enums              = "'" . implode( "','", array_map( 'esc_sql', $qv[ $key ] ) ) . "'";
					$this->query_where .= " AND $field_name IN ($enums)";
				} else {
					$value              = $this->prepare_comparison_value( $qv[ $key ], $field );
					$value              = is_bool( $value ) ? (int) $value : $value;
					$this->query_where .= $wpdb->prepare( " AND $field_name=$data_type", $value ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				}
			}

			// != or NOT IN.
			if ( array_key_exists( "{$key}_not", $qv ) ) {
				if ( is_null( $qv[ "{$key}_not" ] ) || 'null' === $qv[ "{$key}_not" ] ) {
					$this->query_where .= " AND $field_name IS NOT NULL";
				} elseif ( is_array( $qv[ "{$key}_not" ] ) ) {
					if ( $field->is_date_time() ) {
						foreach ( $qv[ "{$key}_not" ] as &$date ) {
							$date = $this->date_to_gmt( $date, $field );
						}
						unset( $date );
					}
					$enums              = "'" . implode( "','", array_map( 'esc_sql', $qv[ "{$key}_not" ] ) ) . "'";
					$this->query_where .= " AND $field_name NOT IN ($enums)";
				} else {
					$value              = $this->prepare_comparison_value( $qv[ "{$key}_not" ], $field );
					$value              = is_bool( $value ) ? (int) $value : $value;
					$this->query_where .= $wpdb->prepare( " AND $field_name<>$data_type", $value ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				}
			}

			// Date queries.
			if ( $field->is_date() ) {
				$date_query = array(
					'column'   => $field_name,
					'relation' => 'AND',
				);

				if ( isset( $qv[ "{$key}_before" ] ) && ( ! empty( $qv[ "{$key}_before" ] ) || is_numeric( $qv[ "{$key}_before" ] ) ) ) {
					$date_query[] = array(
						'before' => $this->date_to_gmt( $qv[ "{$key}_before" ], $field ),
					);
				}

				if ( isset( $qv[ "{$key}_after" ] ) && ( ! empty( $qv[ "{$key}_after" ] ) || is_numeric( $qv[ "{$key}_after" ] ) ) ) {
					$date_query[] = array(
						'after' => $this->date_to_gmt( $qv[ "{$key}_after" ], $field ),
					);
				}

				if ( ! empty( $qv[ "{$key}_query" ] ) && is_array( $qv[ "{$key}_query" ] ) ) {
					$date_query = array_merge( $date_query, $this->prepare_date_query( $qv[ "{$key}_query" ], $field ) );
				}

				if ( 2 < count( $date_query ) ) {
					$date_query         = new \WP_Date_Query( $date_query, $field_name );
					$this->query_where .= $date_query->get_sql();
				}
			}

			// Numbers & Floats.
			if ( $field->is_numeric() || $field->is_float() ) {
				if ( ! empty( $qv[ "{$key}_min" ] ) ) {
					$this->query_where .= $wpdb->prepare( " AND $field_name >= $data_type", $qv[ "{$key}_min" ] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				}

				if ( ! empty( $qv[ "{$key}_max" ] ) ) {
					$this->query_where .= $wpdb->prepare( " AND $field_name <= $data_type", $qv[ "{$key}_max" ] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				}
			}
		}

		// Search.
		$search = '';
		if ( isset( $qv['search'] ) ) {
			$search = trim( $qv['search'] );
		}

		if ( $search ) {
			trim( $search, '*' );

			// If search is <$email>, remove the angle brackets to allow searching by email.
			if ( preg_match( '/^<(.+)>$/', $search, $matches ) ) {
				if ( is_email( $matches[1] ) ) {
					$search = $matches[1];
				}
			}

			$search_columns = array();
			if ( $qv['search_columns'] ) {
				$search_columns = array_intersect( $qv['search_columns'], $all_fields );
			}
			if ( ! $search_columns ) {
				$search_columns = $all_fields;
			}

			$this->query_where .= $this->get_search_sql( $search, $search_columns );
		}

		// Include.
		if ( ! empty( $qv['include'] ) ) {
			$ids                = implode( ',', wp_parse_id_list( $qv['include'] ) );
			$this->query_where .= " AND {$this->prefix_field( 'id' )} IN ($ids)";
		} elseif ( ! empty( $qv['exclude'] ) ) {
			$ids                = implode( ',', wp_parse_id_list( $qv['exclude'] ) );
			$this->query_where .= " AND {$this->prefix_field( 'id' )} NOT IN ($ids)";
		}
	}

	/**
	 * Prepares scalar comparisons while retaining property sanitization callbacks.
	 *
	 * @param mixed $value The query value.
	 * @param \Hizzle\Store\Prop $field The queried property.
	 * @return mixed The prepared comparison value.
	 */
	private function prepare_comparison_value( $value, $field ) {
		if ( $field->is_date_time() ) {
			$value = $this->date_to_gmt( $value, $field );
			if ( empty( $field->sanitize_callback ) ) {
				return $value;
			}
		}

		return $field->sanitize( $value );
	}

	/**
	 * Converts boundaries in nested date clauses, preserving date component queries.
	 *
	 * @param array $query The WP_Date_Query clauses.
	 * @param \Hizzle\Store\Prop $field The queried property.
	 * @return array The prepared clauses.
	 */
	private function prepare_date_query( $query, $field ) {
		foreach ( $query as $key => $value ) {
			if ( 'before' === $key || 'after' === $key ) {
				$query[ $key ] = $this->date_to_gmt( $value, $field );
			} elseif ( is_numeric( $key ) && is_array( $value ) ) {
				$query[ $key ] = $this->prepare_date_query( $value, $field );
			}
		}

		return $query;
	}

	/**
	 * Converts datetime query values to UTC while preserving calendar dates.
	 *
	 * Unqualified strings use the site timezone; numeric values are Unix timestamps.
	 * Date component arrays retain WP_Date_Query's native semantics.
	 *
	 * @param mixed $date The query value.
	 * @param \Hizzle\Store\Prop $field The queried property.
	 * @return mixed The UTC SQL datetime, or the original non-datetime value.
	 */
	private function date_to_gmt( $date, $field ) {
		if ( null === $date || '' === $date || is_array( $date ) ) {
			return $date;
		}

		if ( $date instanceof \DateTimeInterface ) {
			return $field->is_date_time() ? gmdate( 'Y-m-d H:i:s', $date->getTimestamp() ) : $date->format( 'Y-m-d' );
		}

		// Unsupported objects, resources, and booleans must not reach date parsing.
		if ( ! is_string( $date ) && ! is_numeric( $date ) ) {
			return gmdate( 'Y-m-d H:i:s', 0 );
		}

		if ( ! $field->is_date_time() ) {
			return $date;
		}

		if ( is_numeric( $date ) ) {
			return gmdate( 'Y-m-d H:i:s', (int) $date );
		}

		$dt = date_create( $date, wp_timezone() );

		if ( false === $dt ) {
			return gmdate( 'Y-m-d H:i:s', false );
		}

		// Omit the timezone so WP_Date_Query does not convert UTC back to local time.
		return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Used internally to generate an SQL string for searching across multiple columns
	 *
	 * @since 1.0.0
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 *
	 * @param string $search_string The string to search for.
	 * @param array  $cols The columns to search in.
	 * @return string
	 */
	protected function get_search_sql( $search_string, $cols ) {
		global $wpdb;

		$searches = array();
		$string   = trim( $search_string, '%' );
		$like     = '%' . $wpdb->esc_like( $string ) . '%';

		foreach ( $cols as $col ) {
			$field_name = $this->prefix_field( $col );

			if ( 'id' === $col ) {
				$searches[] = $wpdb->prepare( "$field_name = %s", $string ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			} else {
				$searches[] = $wpdb->prepare( "$field_name LIKE %s", $like ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

				// Is the user searching by a display name but the collection only has first_name and last_name fields?
				if ( 'first_name' === $col || 'last_name' === $col ) {
					$name = explode( ' ', $string, 2 );

					if ( 'first_name' === $col && ! empty( $name[0] ) ) {
						$name       = $wpdb->esc_like( $name[0] ) . '%';
						$searches[] = $wpdb->prepare( "{$this->prefix_field( 'first_name' )} LIKE %s", $name ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					}

					if ( 'last_name' === $col && ! empty( $name[1] ) ) {
						$name       = $wpdb->esc_like( $name[1] ) . '%';
						$searches[] = $wpdb->prepare( "{$this->prefix_field( 'last_name' )} LIKE %s", $name ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					}
				}
			}
		}

		return ' AND (' . implode( ' OR ', $searches ) . ')';
	}

	/**
	 * Prepares the ORDER BY query.
	 *
	 * @since 1.0.0
	 * @param array $qv The query vars.
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 */
	public function prepare_orderby_query( $qv ) {
		// 'order' can be either desc or asc.
		$order = $this->parse_order( $qv['order'] ?? 'DESC' );

		// 'orderby' values may be a comma- or space-separated list.
		$ordersby = wp_parse_list( $qv['orderby'] );

		$orderby_array = array();
		foreach ( $ordersby as $_key => $_value ) {
			if ( ! $_value ) {
				continue;
			}

			if ( is_int( $_key ) ) {
				// Integer key means this is a flat array of 'orderby' fields.
				$_orderby = $_value;
				$_order   = $order;
			} else {
				// Non-integer key means the key is the field and the value is ASC/DESC.
				$_orderby = $_key;
				$_order   = $this->parse_order( $_value );
			}

			$parsed = $this->parse_orderby( $_orderby );

			if ( ! $parsed ) {
				continue;
			}

			$orderby_array[] = $parsed . ' ' . $_order;
		}

		if ( ! empty( $orderby_array ) ) {
			$this->query_orderby = 'ORDER BY ' . implode( ', ', $orderby_array );
		} else {
			$this->query_orderby = '';
		}
	}

	/**
	 * Parse and sanitize 'orderby' keys passed to the query.
	 *
	 * @since 1.0.0
	 *
	 * @param string $orderby Alias for the field to order by.
	 * @return string Value to use in the ORDER clause, if `$orderby` is valid.
	 */
	protected function parse_orderby( $orderby ) {
		global $wpdb;

		// Orderby include.
		if ( 'include' === $orderby && ! empty( $this->query_vars['include'] ) ) {
			$include     = wp_parse_id_list( $this->query_vars['include'] );
			$include_sql = implode( ',', $include );
			$field_name  = $this->prefix_field( 'id' );
			return "FIELD( $field_name, $include_sql )";
		}

		// For aggregate queries, allow ordering by aggregate field aliases or cast fields.
		if ( ! empty( $this->query_vars['aggregate'] ) ) {
			// Check if this is an aggregate field alias (e.g., sum_amount, count_id, total_revenue).
			// These are generated by prepare_aggregate_query and don't exist in known_fields.
			// We need to allow any valid SQL identifier that might be an alias.
			if ( preg_match( '/^[a-zA-Z_][a-zA-Z0-9_]*$/', $orderby ) ) {
				return $wpdb->prepare( '%i', $orderby );
			}
		}

		return $this->prefix_field( $orderby );
	}

	/**
	 * Parse an 'order' query variable and cast it to ASC or DESC as necessary.
	 *
	 * @since 1.0.0
	 *
	 * @param string $order The 'order' query variable.
	 * @return string The sanitized 'order' query variable.
	 */
	protected function parse_order( $order ) {
		if ( ! is_string( $order ) || empty( $order ) ) {
			return 'DESC';
		}

		if ( 'ASC' === strtoupper( $order ) ) {
			return 'ASC';
		}

		return 'DESC';
	}

	/**
	 * Fills in missing query variables with default values.
	 *
	 * @since 1.0.0
	 *
	 * @param array $args Query vars.
	 * @return array Complete query variables with undefined ones filled in with defaults.
	 */
	public function fill_query_vars( $args ) {
		$defaults = array(
			'include'        => array(),
			'exclude'        => array(),
			'search'         => '',
			'search_columns' => array(),
			'offset'         => '',
			'per_page'       => -1,
			'page'           => 1,
			'count_total'    => true,
			'count_only'     => false,
			'fields'         => 'all',
			'aggregate'      => false, // pass an array of property_name and function to aggregate the results.
			'meta_query'     => array(),
			'join'           => array(), // pass an array of join aliases to include specific joins.
		);

		if ( isset( $args['number'] ) ) {
			$args['per_page'] = $args['number'];
		}

		if ( ! empty( $args['paged'] ) ) {
			$args['page'] = $args['paged'];
		}

		if ( ! empty( $args['group_by'] ) ) {
			$args['groupby'] = $args['group_by'];
		}

		// Default to ordering by ID ascending when not an aggregate query.
		if ( empty( $args['aggregate'] ) ) {
			$defaults['orderby'] = array( 'id' );
			$defaults['order']   = 'DESC';
		}

		return wp_parse_args( $args, $defaults );
	}

	/**
	 * Prepares known fields for use in a query.
	 */
	protected function prepare_known_fields() {

		$this->known_fields = $this->get_collection()->get_known_fields();

		if ( ! isset( $this->known_fields['joins'] ) ) {
			$this->known_fields['joins'] = array();
		}

		// Add requested joins if any.
		if ( ! empty( $this->query_vars['join'] ) ) {
			foreach ( wp_parse_list( $this->query_vars['join'] ) as $join_alias ) {
				$collection = $this->get_joined_collection( $join_alias );

				$this->known_fields['joins'][ $join_alias ] = $collection->get_known_fields();
			}
		}
	}

	/**
	 * Validates a registered field and returns its quoted, qualified SQL name.
	 *
	 * @param string $field
	 * @since 1.0.0
	 * @return string|false
	 */
	public function prefix_field( $field ) {
		global $wpdb;

		$collection = $this->get_collection();

		// Check for joined table field (format: join_alias.field_name or join_alias__field_name).
		if ( false !== strpos( $field, '.' ) || false !== strpos( $field, '__' ) ) {
			$separator = false !== strpos( $field, '.' ) ? '.' : '__';
			$parts     = explode( $separator, $field );

			if ( 2 === count( $parts ) && ! empty( $this->known_fields['joins'][ $parts[0] ] ) ) {
				// Validate the raw registry name, then quote each part separately.
				// Quoting alias.column as one %i would name a different, literal column.
				if ( in_array( $parts[1], $this->known_fields['joins'][ $parts[0] ]['main'], true ) || 'id' === strtolower( $field ) ) {
					return $wpdb->prepare( '%i.%i', $parts[0], $parts[1] );
				}
			}
		}

		// Main db table field.
		if ( in_array( $field, $this->known_fields['main'], true ) || 'id' === strtolower( $field ) ) {
			$table = $collection->get_db_table_name();
			return $wpdb->prepare( '%i.%i', $table, $field );
		}

		// Posts table fields.
		if ( in_array( $field, $this->known_fields['post'], true ) ) {
			$field = $collection->post_map[ $field ];
			return $wpdb->prepare( '%i.%i', $wpdb->posts, $field );
		}

		// Uknown field.
		return false;
	}

	/**
	 * Retrieves the query results.
	 *
	 * @return array[]|int[]|Record[]|\stdClass
	 */
	public function get_results() {
		return $this->results;
	}

	/**
	 * Return the total number of records for the current query.
	 *
	 * @since 1.0.0
	 *
	 * @return int Number of total records.
	 */
	public function get_total() {
		return $this->total_results;
	}

	/**
	 * Runs the query.
	 *
	 */
	protected function query_results() {
		global $wpdb;

		$this->total_results = 0;

		// Maybe abort if we're only counting.
		if ( ! empty( $this->query_vars['count_only'] ) ) {
			$this->total_results = $wpdb->get_var( "SELECT $this->query_fields $this->query_from $this->query_join $this->query_where" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			return;
		}

		// Allow third party plugins to modify the query.
		$collection    = Collection::instance( $this->collection_name );
		$this->results = apply_filters_ref_array( $collection->hook_prefix( 'pre_query' ), array( null, &$this ) );

		if ( is_wp_error( $this->results ) ) {
			return;
		}

		// Run query if it was not short-circuted.
		if ( null === $this->results ) {
			$this->request = "SELECT $this->query_fields $this->query_from $this->query_join $this->query_where $this->query_orderby $this->query_limit";

			if ( ( is_array( $this->query_vars['fields'] ) && 1 !== count( $this->query_vars['fields'] ) ) || 'all' === $this->query_vars['fields'] ) {
				$this->results = $wpdb->get_results( $this->request ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			} else {
				$this->results = $wpdb->get_col( $this->request ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}

			if ( ! empty( $this->count_field ) ) {
				$this->total_results = (int) $wpdb->get_var( "SELECT $this->count_field $this->query_from $this->query_join $this->query_where" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
		}

		// Maybe init objects.
		if ( $this->results && 'all' === $this->query_vars['fields'] ) {
			$results       = $this->results;
			$this->results = array();

			foreach ( $results as $result ) {
				if ( isset( $result->id ) ) {
					// Cache object.
					$collection->update_cache( (array) $result );

					// Replace raw data with Record objects.
					$this->results[] = $collection->get( $result->id );
				}
			}
		}
	}

	/**
	 * Retrieves the aggregate results.
	 *
	 * @return int|float|array
	 */
	public function get_aggregate() {
		return $this->aggregate;
	}

	/**
	 * RUns an aggregate query.
	 *
	 */
	protected function query_aggregate() {
		global $wpdb;

		$this->total_results = 0;

		// Allow third party plugins to modify the query.
		$collection      = Collection::instance( $this->collection_name );
		$this->aggregate = apply_filters_ref_array( $collection->hook_prefix( 'pre_aggregate_query' ), array( null, &$this ) );

		// Run query if it was not short-circuted.
		if ( null === $this->aggregate ) {
			$this->request   = "SELECT $this->query_fields $this->query_from $this->query_join $this->query_where $this->query_groupby $this->query_orderby $this->query_limit";
			$this->aggregate = $wpdb->get_results( $this->request ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

			// Calculate total results if requested (without ORDER BY, and LIMIT).
			if ( ! empty( $this->query_vars['count_total_aggregate_results'] ) ) {
				$this->total_results = (int) $wpdb->get_var( "SELECT COUNT(*) AS total_rows FROM (SELECT $this->query_fields $this->query_from $this->query_join $this->query_where $this->query_groupby) as grouped_results;" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
		}
	}
}
