<?php

namespace Hizzle\Store;

defined( 'ABSPATH' ) || exit;

/** WordPress abilities for a collection with a datastore REST controller. */
class Abilities {
	/** @var array Collections already connected to registration hooks. */
	private static $registered = array();
	/** @var REST_Controller Collection REST controller. */
	private $controller;

	/**
	 * Bind one controller to the WordPress registration hooks.
	 *
	 * @param string          $store      Store namespace used for the ability category.
	 * @param string          $name       Collection name within the store.
	 * @param REST_Controller $controller Controller that serves the collection.
	 */
	public static function init( $store, $name, $controller ) {
		$key = $store . '/' . $name;
		if ( isset( self::$registered[ $key ] ) ) {
			return;
		}
		self::$registered[ $key ] = true;
		$abilities                = new self( $controller );
		add_action( 'wp_abilities_api_init', array( $abilities, 'register' ) );
		add_action(
			'wp_abilities_api_categories_init',
			static function () use ( $store ) {
				$slug = self::slug( $store );
				if ( ! wp_has_ability_category( $slug ) ) {
					wp_register_ability_category(
						$slug,
						array(
							'label'       => ucfirst( $store ),
							'description' => sprintf( 'Read records in the %s store.', $store ),
						)
					);
				}
			},
			20
		);
	}

	/**
	 * Retain the controller for schemas, permissions, and tabs.
	 *
	 * @param REST_Controller $controller Controller that serves the collection.
	 */
	private function __construct( $controller ) {
		$this->controller = $controller;
	}

	/**
	 * Convert datastore identifiers to WordPress ability slugs.
	 *
	 * @param string $name Store namespace or collection ability identifier.
	 * @return string Sanitized slug for the WordPress abilities registry.
	 */
	private static function slug( $name ) {
		return sanitize_title( str_replace( '_', '-', $name ) );
	}

	/**
	 * Filter enabled reads for a whole store or a single collection.
	 *
	 * @param Collection $collection Collection whose read operations are being registered.
	 * @return string[] Enabled operation names.
	 */
	public static function operations( $collection ) {
		return (array) apply_filters( $collection->get_namespace() . '_read_abilities', array( 'list', 'get', 'aggregate', 'tab', 'field-options', 'schema' ), $collection );
	}

	/**
	 * Filter enabled writes independently of collection read operations.
	 *
	 * @param Collection $collection Collection whose write operations are being registered.
	 * @return string[] Enabled write operation names.
	 */
	public static function write_operations( $collection ) {
		return (array) apply_filters( $collection->get_namespace() . '_write_abilities', array( 'create', 'update', 'delete' ), $collection );
	}

	/**
	 * Backwards-compatible wrapper for complete property ability descriptions.
	 *
	 * @param Collection $collection Collection supplied by the legacy caller.
	 * @param Prop|null  $prop Property to describe, or NULL to retain the fallback.
	 * @param string     $description Contextual fallback description.
	 * @param string     $operation Read, create, update, write, or delete.
	 * @return string
	 */
	public static function describe_field( $collection, $prop, $description, $operation = 'read' ) {
		return $prop ? $prop->get_abilities_description( $operation, $description, $collection ) : $description;
	}

	/** Register schemas when WordPress initializes the abilities registry. */
	public function register() {
		$collection = $this->controller->fetch_collection();
		if ( ! $collection ) {
			return;
		}
		$enabled = array_merge( self::operations( $collection ), self::write_operations( $collection ) );
		if ( ! $enabled ) {
			return;
		}
		$name     = $collection->get_name();
		$single   = $collection->get_singular_name() ?: $name;
		$store    = $collection->get_namespace();
		$singular = $collection->get_label( 'abilities_singular', str_replace( array( '-', '_' ), ' ', "$store $single" ) );
		$plural   = $collection->get_label( 'abilities_plural', str_replace( array( '-', '_' ), ' ', "$store $name" ) );
		$query    = $this->query_schema( $collection );
		$props    = $collection->get_rest_schema()['properties'];
		$choices  = array();
		foreach ( $collection->get_props() as $prop ) {
			if ( ! isset( $props[ $prop->name ] ) ) {
				continue;
			}
			$props[ $prop->name ]['description'] = $prop->get_abilities_description( 'read', $props[ $prop->name ]['description'] ?? '' );
			if ( $prop->is_tokens || null !== $prop->enum ) {
				$choices[] = $prop->name;
			}
		}

		$id     = array(
			'id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		if ( isset( $props['id']['description'] ) ) {
			$id['id']['description'] = $props['id']['description'];
		}

		if ( in_array( 'schema', $enabled, true ) ) {
			$this->add(
				'schema',
				"get-$single-collection-schema",
				"Get $singular collection schema",
				"Discover fields, field meanings, option lookups, filters, aggregate inputs, and registered joins for $plural. Read important_info before constructing queries. Returns metadata without fetching records or enumerating field values.",
				array(),
				array(),
				array(
					'collection'     => array( 'type' => 'object' ),
					'important_info' => array( 'type' => 'object' ),
					'fields'         => array( 'type' => 'object' ),
					'query_schema'   => array( 'type' => 'object' ),
					'joins'          => array( 'type' => 'object' ),
					'tools'          => array( 'type' => 'object' ),
				)
			);
		}

		if ( in_array( 'list', $enabled, true ) ) {
			$this->add(
				'list',
				"list-$name",
				"List $plural",
				"List $plural using filters, sorting and pagination.",
				$query,
				array(),
				array(
					$name         => array(
						'type'  => 'array',
						'items' => $this->record_schema( $collection ),
					),
					'total'       => array(
						'type'        => 'integer',
						'description' => 'Number of matching records across all pages.',
					),
					'total_pages' => array(
						'type'        => 'integer',
						'description' => 'Number of result pages at the current page size.',
					),
				)
			);
		}
		if ( in_array( 'get', $enabled, true ) ) {
			$this->add( 'get', "get-$single", "Get $singular", "Retrieve one $singular. Supply exactly one identifier.", $this->selectors( $collection ) );
		}
		if ( in_array( 'create', $enabled, true ) ) {
			$fields   = $this->write_fields( $collection, 'create' );
			$required = array_keys( array_filter( $fields, static function ( $field ) { return ! empty( $field['required'] ); } ) );
			$this->add( 'create', "create-$single", "Create $singular", "Create one $singular. Omitted optional fields use the collection's creation defaults.", $fields, $required );
		}
		if ( in_array( 'update', $enabled, true ) ) {
			$this->add(
				'update',
				"update-$single",
				"Update $singular",
				"Update one $singular. Supply exactly one identifier and put changes in fields. Omitted fields remain unchanged; fields can change the unique key used to select the record.",
				$this->selectors( $collection, 'update' ) + array(
					'fields' => array(
						'type'                 => 'object',
						'properties'           => $this->write_fields( $collection, 'update' ),
						'minProperties'        => 1,
						'additionalProperties' => false,
					),
				),
				array( 'fields' )
			);
		}
		if ( in_array( 'delete', $enabled, true ) ) {
			$this->add(
				'delete',
				"delete-$single",
				"Delete $singular",
				( $collection->is_cpt() ? "Delete one $singular following WordPress deletion/trash behavior." : "Permanently delete one $singular." ) . " Supply exactly one identifier: id or one of the advertised unique keys.",
				$this->selectors( $collection, 'delete' ),
				array(),
				array( 'deleted' => array( 'type' => 'boolean', 'description' => 'Whether the selected record was successfully deleted or moved to trash.' ) )
			);
		}
		if ( $choices && in_array( 'field-options', $enabled, true ) ) {
			$this->add(
				'field-options',
				"get-$single-field-options",
				"Get $singular field options",
				"Look up choices for $plural. Match the display label and pass its stored value.",
				array(
					'field' => array(
						'type' => 'string',
						'enum' => $choices,
					),
				),
				array( 'field' ),
				array(
					'options' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'value' => array( 'type' => 'string' ),
								'label' => array( 'type' => 'string' ),
							),
							'required'   => array( 'value', 'label' ),
						),
					),
				)
			);
		}
		if ( in_array( 'tab', $enabled, true ) ) {
			$tabs = array_filter(
				$this->controller->get_record_tabs(),
				static function ( $tab ) {
					return is_callable( $tab['callback'] ?? null );
				}
			);
			if ( $tabs ) {
				$this->add(
					'tab',
					"get-$single-tab",
					"Get $singular tab",
					"Read a registered tab for one $singular.",
					$id + array(
						'tab_id' => array(
							'type' => 'string',
							'enum' => array_keys( $tabs ),
						),
					),
					array( 'id', 'tab_id' )
				);
			}
		}
		if ( in_array( 'aggregate', $enabled, true ) ) {
			$this->add(
				'aggregate',
				"aggregate-$name",
				"Summarize $plural",
				"Calculate counts and summary statistics for $plural. Supports multiple functions per field, arithmetic expressions, date grouping, sorting, and result limits." . ( isset( $query['join'] ) ? ' Inspect the join input for available relationships and related field-discovery tools.' : '' ),
				$this->aggregate_schema( $collection, $query ),
				array( 'aggregate' )
			);
		}
	}

	/**
	 * Build shared single-record selectors from the configured unique keys.
	 *
	 * @param Collection $collection Collection whose identifiers are supported by REST.
	 * @param string     $operation Property description operation: read or delete.
	 * @return array Selector schemas; callers must supply exactly one selector.
	 */
	private function selectors( $collection, $operation = 'read' ) {
		$props     = $collection->get_rest_schema()['properties'];
		$selectors = array( 'id' => array( 'type' => 'integer', 'minimum' => 1 ) );
		foreach ( array_unique( array_merge( array( 'id' ), $collection->keys['unique'] ?? array() ) ) as $key ) {
			if ( ! isset( $props[ $key ] ) ) {
				continue;
			}
			$prop                    = $collection->get_prop( $key );
			$selector                = array_intersect_key( $props[ $key ], array_flip( array( 'maxLength', 'format' ) ) );
			$selector['description'] = $prop ? $prop->get_abilities_description( $operation, $props[ $key ]['description'] ?? '' ) : ( $props[ $key ]['description'] ?? '' );
			$selector['type']        = 'id' === $key || in_array( 'integer', (array) $props[ $key ]['type'], true ) ? 'integer' : 'string';
			if ( 'id' === $key ) {
				$selector['minimum'] = 1;
			} elseif ( 'string' === $selector['type'] ) {
				$selector['minLength'] = 1;
			}
			if ( 'email' === $key ) {
				$selector['format'] = 'email';
			}
			$selectors[ $key ] = $selector;
		}
		return $selectors;
	}

	/**
	 * Derive agent-writable fields from the effective REST arguments and UI exclusions.
	 *
	 * @param Collection $collection Collection supplying the field definitions.
	 * @param string     $operation Create or update.
	 * @return array Field schemas; required flags are lifted onto the create input.
	 */
	private function write_fields( $collection, $operation ) {
		$method = 'create' === $operation ? \WP_REST_Server::CREATABLE : \WP_REST_Server::EDITABLE;
		$args   = $this->controller->get_endpoint_args_for_item_schema( $method );
		$fields = array();
		$skip   = array_merge( $collection->hidden, $collection->ignore, array( 'id', 'metadata' ) );
		foreach ( $args as $name => $schema ) {
			$base = explode( '::', $name )[0];
			$prop = $collection->get_prop( $base );
			if ( ! $prop || $prop->readonly || $prop->is_dynamic || in_array( $base, $skip, true ) ) {
				continue;
			}
			$schema['description'] = $prop->get_abilities_description( $operation, $schema['description'] ?? '' );
			$fields[ $name ]       = $schema;
		}
		/**
		 * Allow a collection to opt writable virtual properties into its agent inputs.
		 *
		 * @param array      $fields Agent-writable REST property schemas.
		 * @param string     $operation Create or update.
		 * @param Collection $collection Collection supplying the fields.
		 */
		return apply_filters( 'hizzle_store_collection_ability_write_fields', $fields, $operation, $collection );
	}

	/**
	 * Get the discovery ability identifier shared by descriptions and response metadata.
	 *
	 * @param Collection $collection Collection being described.
	 * @return string
	 */
	private static function schema_ability_name( $collection ) {
		return self::slug( $collection->get_namespace() ) . '/get-' . self::slug( $collection->get_singular_name() ?: $collection->get_name() ) . '-collection-schema';
	}

	/**
	 * Describe query filters once for both executable tools and schema discovery.
	 *
	 * @param Collection $collection Collection supplying filters.
	 * @return array Query input properties, retaining REST validation callbacks until normalization.
	 */
	private function query_schema( $collection ) {
		$query = $collection->get_query_schema();
		foreach ( $collection->get_props() as $prop ) {
			foreach ( array_keys( $prop->get_query_schema() ) as $filter ) {
				if ( isset( $query[ $filter ] ) ) {
					$query[ $filter ]['description'] = $prop->get_abilities_description( 'read', $query[ $filter ]['description'] ?? '' );
				}
			}
		}
		$query += array(
			'page' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		if ( isset( $query['join'] ) ) {
			$query['join']['description'] = $this->describe_joins( $collection );
		}
		return $query;
	}

	/**
	 * Build compact discovery metadata after the collection read permission check.
	 *
	 * Values and suggestions are deliberately resolved only by the field-options ability:
	 * token inventories can be large, dynamic, or require an additional database query.
	 *
	 * @param Collection $collection Collection being inspected.
	 * @return array Agent-facing schema without admin presentation settings or record data.
	 */
	private function collection_schema( $collection ) {
		$enabled = array_merge( self::operations( $collection ), self::write_operations( $collection ) );
		$store   = self::slug( $collection->get_namespace() );
		$name    = self::slug( $collection->get_name() );
		$single  = self::slug( $collection->get_singular_name() ?: $collection->get_name() );
		$tools   = array();
		foreach ( array(
			'schema'        => self::schema_ability_name( $collection ),
			'list'          => "$store/list-$name",
			'get'           => "$store/get-$single",
			'create'        => "$store/create-$single",
			'update'        => "$store/update-$single",
			'delete'        => "$store/delete-$single",
			'aggregate'     => "$store/aggregate-$name",
			'field-options' => "$store/get-$single-field-options",
			'tab'           => "$store/get-$single-tab",
		) as $operation => $ability ) {
			if ( in_array( $operation, $enabled, true ) && wp_has_ability( $ability ) ) {
				$tools[ $operation ] = $ability;
			}
		}
		$query  = $this->query_schema( $collection );
		$rest   = $this->controller->get_item_schema()['properties'] ?? array();
		$create = $this->controller->get_endpoint_args_for_item_schema( \WP_REST_Server::CREATABLE );
		$main   = $collection->get_known_fields()['main'];
		$fields = array();
		foreach ( $collection->get_props() as $prop ) {
			if ( ! isset( $rest[ $prop->name ] ) ) {
				continue;
			}
			$definition                  = $rest[ $prop->name ];
			$field                       = self::normalize_schema( array_intersect_key( $definition, array_flip( array( 'type', 'format', 'items', 'properties', 'default', 'minLength', 'maxLength', 'pattern', 'minimum', 'maximum' ) ) ) );
			$field['label']              = $prop->label ?: $prop->name;
			$field['description']        = $prop->get_abilities_description( 'read', $definition['description'] ?? '' );
			$field['context']            = $definition['context'] ?? array();
			$field['readonly']           = ! empty( $definition['readonly'] );
			$field['required_on_create'] = ! empty( $create[ $prop->name ]['required'] );
			$field['nullable']           = in_array( 'null', (array) ( $definition['type'] ?? array() ), true );
			$field['multiple']           = in_array( 'array', (array) ( $definition['type'] ?? array() ), true );
			$field['is_dynamic']         = (bool) $prop->is_dynamic;
			$field['is_date']            = $prop->is_date();
			$field['is_date_time']       = $prop->is_date_time();
			$field['is_tokens']          = (bool) $prop->is_tokens;
			$field['has_options']        = $prop->is_tokens || null !== $prop->enum;
			$field['query_filters']      = array_values( array_intersect( array_keys( $prop->get_query_schema() ), array_keys( $query ) ) );
			$field['aggregatable']       = in_array( $prop->name, $main, true );
			if ( $field['has_options'] && isset( $tools['field-options'] ) ) {
				$field['options_lookup'] = array(
					'ability' => $tools['field-options'],
					'input'   => array( 'field' => $prop->name ),
				);
			}
			$fields[ $prop->name ] = $field;
		}
		$joins = array();
		foreach ( $collection->joins as $alias => $config ) {
			$on    = $config['on'] ?? '';
			$parts = preg_split( '/\.|__/', $on );
			$type  = strtoupper( $config['type'] ?? 'INNER' );
			$join  = array(
				'collection'        => $config['collection'],
				'on'                => $on,
				'foreign_key'       => $config['foreign_key'] ?? 'id',
				'type'              => in_array( $type, array( 'INNER', 'LEFT', 'RIGHT' ), true ) ? $type : 'INNER',
				'requires'          => count( $parts ) > 1 && isset( $collection->joins[ $parts[0] ] ) ? array( $parts[0] ) : array(),
				'field_prefix'      => $alias . '.',
				'expression_prefix' => $alias . '__',
			);
			try {
				$related = Collection::instance( $config['collection'] );
				$ability = self::schema_ability_name( $related );
				if ( in_array( 'schema', self::operations( $related ), true ) && wp_has_ability( $ability ) ) {
					$join['schema_ability'] = $ability;
				}
			} catch ( Store_Exception $exception ) {
				// A configured relationship may refer to an inactive extension's collection.
			}
			$joins[ $alias ] = $join;
		}
		$response = array(
			'collection'     => array(
				'namespace'     => $collection->get_namespace(),
				'name'          => $collection->get_name(),
				'singular_name' => $collection->get_singular_name(),
				'unique_keys'   => array_keys( $this->selectors( $collection ) ),
				'label'         => $collection->get_label( 'name', $collection->get_name() ),
				'description'   => $collection->get_abilities_description( 'schema', 'Inspect this collection and its supported queries.' ),
			),
			'important_info' => array(
				'field_names'       => 'Fields are keyed by their exact property names. Use these keys in queries and writes, not display labels. type/anyOf and other JSON Schema keywords describe values. Individual tools retain the authoritative input schemas and required arguments.',
				'has_options'       => 'True means the field has configured choices or token suggestions. When is_tokens is false, select a stored value from the lookup. When is_tokens is true, the suggestions are not exhaustive.',
				'is_tokens'         => 'True means values are open-ended: option lookups return suggestions, and new values are accepted subject to other field validation. False does not itself mean a field has fixed choices; check has_options.',
				'options_lookup'    => 'For has_options fields, call options_lookup.ability with options_lookup.input to get current stored values and display labels, including configured choices without assigned records. Pass stored values, not labels. Enum values and suggestions are not embedded here. If no lookup is advertised, that operation is unavailable.',
				'is_date'           => 'True for date-like storage: DATE, DATETIME, or TIMESTAMP. If is_date_time is false, the field is date-only (YYYY-MM-DD). These flags do not change the JSON value type.',
				'is_date_time'      => 'True for DATETIME or TIMESTAMP: the value includes a date and a time. Follow field descriptions and query formats; this flag alone does not specify timezone. Aggregate date grouping uses the configured site timezone.',
				'is_dynamic'        => 'True means the field is computed rather than stored as a main-table column. Do not assume every readable field can be filtered or aggregated; consult query_filters and aggregatable.',
				'field_constraints' => 'readonly describes the REST field, not the current user permissions. required_on_create comes from the REST creation schema. nullable means the value schema accepts null. multiple means the value schema accepts an array. context lists REST response contexts; record/list abilities request edit context for raw values.',
				'writes'            => 'Create inputs come from the REST creation schema, including required fields. Update accepts exactly one identifier plus a non-empty fields object and preserves omitted fields. Hidden, ignored, readonly, dynamic and arbitrary metadata fields are excluded from agent writes. Write operations use the REST routes and their permissions, validation and sanitization; discovery does not grant write permission.',
				'query_schema'      => 'JSON Schema for list/query inputs. query_filters lists the filters belonging to each field, including date and exclusion variants. Use only inputs advertised by the tool being called; discovery does not grant permission to execute a disabled operation.',
				'aggregate_schema'  => 'When aggregation is enabled, this is its input JSON Schema. Aggregate several fields by adding field keys; each accepts a function or function/configuration list. COUNT with distinct:true counts unique non-null values. groupby supports fields, field lists, date parts, and aliases. extra_fields uses MIN within each group.',
				'joins'             => 'Only registered join aliases are supported. Include requires dependencies first, then the alias in join. Use field_prefix for aggregate/groupby/extra_fields and expression_prefix in arithmetic expressions. schema_ability discovers the related collection. Joins may multiply rows and inflate sums or averages; distinct counts do not fix those sums.',
			),
			'fields'         => $fields ?: (object) array(),
			'query_schema'   => self::normalize_schema(
				array(
					'type'                 => 'object',
					'properties'           => $query,
					'additionalProperties' => false,
				)
			),
			'joins'          => $joins ?: (object) array(),
			'tools'          => $tools ?: (object) array(),
		);
		if ( in_array( 'aggregate', $enabled, true ) ) {
			$response['aggregate_schema'] = self::normalize_schema(
				array(
					'type'                 => 'object',
					'properties'           => $this->aggregate_schema( $collection, $query ),
					'required'             => array( 'aggregate' ),
					'additionalProperties' => false,
				)
			);
		}
		$response['important_info'] = array_merge( $response['important_info'], $collection->get_abilities_important_info( 'schema' ) );
		foreach ( $enabled as $operation ) {
			$info = $collection->get_abilities_important_info( 'get' === $operation ? 'read' : $operation, false );
			if ( $info ) {
				$response['important_info']['operations'][ $operation ] = $info;
			}
		}
		/**
		 * Filter compact discovery metadata without changing ordinary REST or table schemas.
		 *
		 * @param array      $response   Discovery metadata and important field guidance.
		 * @param Collection $collection Collection being inspected.
		 */
		return apply_filters( 'hizzle_store_collection_abilities_schema', $response, $collection );
	}

	/**
	 * Describe configured joins and the related abilities that expose their fields.
	 *
	 * @param Collection $collection Collection whose joins are available.
	 * @return string
	 */
	private function describe_joins( $collection ) {
		$description = 'Join registered aliases in dependency order before using alias.field in aggregate, groupby, or extra_fields (expressions use alias__field). Joins may multiply rows. To count each base record once, use {"aggregate":{"id":[{"function":"COUNT","distinct":true}]}}. Distinct counts do not prevent joins from multiplying SUM or AVG inputs.';
		foreach ( $collection->joins as $alias => $config ) {
			$description .= sprintf( ' %s: %s = %s.%s.', $alias, $config['on'] ?? '', $alias, $config['foreign_key'] ?? 'id' );
			if ( false !== strpos( $config['on'] ?? '', '.' ) ) {
				$description .= sprintf( ' Include %s first.', explode( '.', $config['on'] )[0] );
			}
			try {
				$related = Collection::instance( $config['collection'] );
			} catch ( Store_Exception $exception ) {
				continue;
			}
			if ( ! isset( self::$registered[ $related->get_namespace() . '/' . $related->get_name() ] ) ) {
				continue;
			}
			$operations = self::operations( $related );
			$namespace  = self::slug( $related->get_namespace() );
			if ( in_array( 'schema', $operations, true ) ) {
				$description .= sprintf( ' Discover related fields with %s; prefix stored field names with %s.', self::schema_ability_name( $related ), $alias . '.' );
			} elseif ( in_array( 'list', $operations, true ) ) {
				$tool         = $namespace . '/list-' . self::slug( $related->get_name() );
				$description .= sprintf( ' Inspect the input fields of %s for related field names; prefix stored field names with %s.', $tool, $alias . '.' );
			} elseif ( in_array( 'get', $operations, true ) ) {
				$tool         = $namespace . '/get-' . self::slug( $related->get_singular_name() ?: $related->get_name() );
				$description .= sprintf( ' Inspect the output schema of %s for related fields; prefix stored field names with %s.', $tool, $alias . '.' );
			}
		}
		return $description;
	}

	/**
	 * Expose the aggregate query engine's reporting inputs, including joined columns.
	 *
	 * @param Collection $collection Collection being summarized.
	 * @param array      $query      Query filters with ability descriptions.
	 * @return array Aggregate input properties.
	 */
	private function aggregate_schema( $collection, $query ) {
		$fields = array_fill_keys( $collection->get_known_fields()['main'], true );
		foreach ( $collection->joins as $alias => $config ) {
			try {
				$related = Collection::instance( $config['collection'] );
			} catch ( Store_Exception $exception ) {
				continue;
			}
			foreach ( $related->get_known_fields()['main'] as $field ) {
				$fields[ $alias . '.' . $field ] = true;
			}
		}
		$field                      = array(
			'type' => 'string',
			'enum' => array_keys( $fields ),
		);
		$function                   = array(
			'type' => 'string',
			'enum' => array( 'COUNT', 'MIN', 'MAX', 'SUM', 'AVG' ),
		);
		$identifier                 = array(
			'type'    => 'string',
			'pattern' => '^[a-zA-Z_][a-zA-Z0-9_]*$',
		);
		$config                     = array(
			'type'                 => 'object',
			'properties'           => array(
				'function'   => $function,
				'expression' => array(
					'type'        => 'string',
					'description' => 'Arithmetic using stored field names, numbers and +, -, *, /, for example amount * currency_rate. Joined fields use alias__field and require their alias in join.',
				),
				'as'         => $identifier,
				'distinct'   => array( 'type' => 'boolean' ),
			),
			'required'             => array( 'function' ),
			'additionalProperties' => false,
		);
		$metric                     = array(
			'anyOf' => array(
				$function,
				array(
					'type'     => 'array',
					'minItems' => 1,
					'items'    => array( 'anyOf' => array( $function, $config ) ),
				),
			),
		);
		$groups                     = array_fill_keys( array_keys( $fields ), $identifier );
		$properties                 = array_diff_key( $query, array_flip( array( 'page', 'paged', 'per_page', 'offset', 'order', 'orderby' ) ) );
		$properties['aggregate']    = array(
			'type'                 => 'object',
			'description'          => 'Aggregate multiple fields in one request by adding one key per stored field. Map each field to COUNT, MIN, MAX, SUM, AVG, or a list of functions or configuration objects. Each configuration requires function and accepts expression, as, and distinct (boolean). Set distinct to true with COUNT to count unique non-null values of that field. Expressions use arithmetic on stored fields; joined fields use alias__field. Example: {"amount":[{"function":"SUM","expression":"amount * currency_rate"},"AVG"],"id":[{"function":"COUNT","distinct":true}]}. This returns sum_amount, avg_amount, and count_id together. Default result names are lowercase function_field; dots become underscores. Use as to override a result name. Base fields: ' . implode( ', ', $collection->get_known_fields()['main'] ) . '. For joined fields, inspect join guidance and the supported groupby fields.',
			// A typed map avoids repeating the full function schema for every joined column.
			// Query::prefix_field still validates field names against registered collections.
			'additionalProperties' => $metric,
			'minProperties'        => 1,
		);
		$properties['groupby']      = array(
			'description' => 'A stored field, a list of fields, or a field-to-date-part/alias map. Date parts: hour, day, week, month, year, day_of_week (Monday=0), interpreted in the site timezone. Date results use cast_field aliases; other map values name the result column. Example: {"date_completed":"month"} or {"customers.country":"name"}.',
			'anyOf'       => array(
				$field,
				array(
					'type'  => 'array',
					'items' => $field,
				),
				array(
					'type'                 => 'object',
					'properties'           => $groups,
					'additionalProperties' => false,
				),
			),
		);
		$properties['extra_fields'] = array(
			'description' => 'Additional stored fields to return. Each uses MIN within its group, so choose fields whose values are consistent within that group.',
			'anyOf'       => array(
				$field,
				array(
					'type'  => 'array',
					'items' => $field,
				),
			),
		);
		$properties['orderby']      = array(
			'type'        => 'string',
			'description' => 'Result column to sort by, such as sum_amount, count_id, cast_date_completed, or a custom as/group alias.',
			'pattern'     => '^[a-zA-Z_][a-zA-Z0-9_]*$',
		);
		$properties['order']        = array(
			'type' => 'string',
			'enum' => array( 'asc', 'desc' ),
		);
		$properties['number']       = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => 'Maximum number of summary rows to return. Omit to return all groups.',
		);
		if ( isset( $properties['join'] ) ) {
			$aliases            = implode( '|', array_map( 'preg_quote', array_keys( $collection->joins ) ) );
			$properties['join'] = array(
				'description' => $this->describe_joins( $collection ),
				'anyOf'       => array(
					array(
						'type'        => 'string',
						'description' => 'One alias or comma-separated aliases in dependency order.',
						'pattern'     => '^(' . $aliases . ')(\s*,\s*(' . $aliases . '))*$',
					),
					array(
						'type'  => 'array',
						'items' => array(
							'type' => 'string',
							'enum' => array_keys( $collection->joins ),
						),
					),
				),
			);
		}
		return $properties;
	}

	/**
	 * Register one operation using the collection's corresponding REST access policy.
	 *
	 * @param string   $operation   Operation: list, get, delete, tab, aggregate, field-options, or schema.
	 * @param string   $slug        Ability identifier before the store namespace is added.
	 * @param string   $label       Display name shown to ability consumers.
	 * @param string   $description Description of what the ability does.
	 * @param array    $properties  Input property schemas keyed by input name.
	 * @param string[] $required    Optional. Names of required input properties.
	 * @param array    $output      Optional. Output property schemas keyed by name. All supplied properties are required.
	 */
	private function add( $operation, $slug, $label, $description, $properties, $required = array(), $output = array() ) {
		$collection = $this->controller->fetch_collection();
		$store      = self::slug( $collection->get_namespace() );
		$route      = $this->controller->get_collection_route();
		$input      = array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
		if ( $required ) {
			$input['required'] = $required;
		} elseif ( in_array( $operation, array( 'get', 'delete' ), true ) ) {
			$input['minProperties'] = 1;
			// Enforce exactly one selector in callbacks; some MCP clients miscount maxProperties.
		} else {
			$input['default'] = array();
		}
		$output_schema = array( 'type' => 'object' );
		if ( $output ) {
			$output_schema['properties'] = $output;
			$output_schema['required']   = array_keys( $output );
		}
		if ( in_array( $operation, array( 'get', 'create', 'update' ), true ) ) {
			$output_schema = $this->record_schema( $collection );
		} elseif ( 'tab' === $operation ) {
			$output_schema['properties'] = array(
				'results' => array(
					'type'        => array( 'array', 'object', 'string', 'number', 'integer', 'boolean', 'null' ),
					'description' => 'Content returned by the selected tab. Its structure depends on the registered tab callback.',
				),
			);
			$output_schema['required']   = array( 'results' );
		} elseif ( 'aggregate' === $operation ) {
			$output_schema['properties'] = array(
				'results' => array(
					'type'        => 'array',
					'description' => 'Summary rows. Columns use lowercase function_field aliases such as count_id. Grouped rows also include the groupby field.',
					'items'       => array( 'type' => 'object' ),
				),
			);
			$output_schema['required']   = array( 'results' );
		}
		if ( 'schema' !== $operation && in_array( 'schema', self::operations( $collection ), true ) ) {
			$description .= sprintf( ' Inspect %s for field meanings, available filters, options lookups, and join capabilities.', self::schema_ability_name( $collection ) );
		}
		wp_register_ability(
			$store . '/' . self::slug( $slug ),
			array(
				'label'               => $label,
				'description'         => $collection->get_abilities_description( 'get' === $operation ? 'read' : $operation, $description ),
				'category'            => $store,
				'input_schema'        => self::normalize_schema( $input ),
				'output_schema'       => self::normalize_schema( $output_schema ),
				'permission_callback' => function ( $args = array() ) use ( $operation, $route, $collection ) {
					/**
					 * Fires on entry to the permission callback.
					 *
					 * @param string     $operation  Collection operation name.
					 * @param string     $route      Collection REST path.
					 * @param Collection $collection Collection whose access is being checked.
					 * @param array      $args       Caller input supplied to the permission check.
					 */
					do_action( 'hizzle_store_ability_permission_check', $operation, $route, $collection, $args );

					if ( in_array( $operation, array( 'get', 'delete' ), true ) && ( ! is_array( $args ) || 1 !== count( $args ) ) ) {
						return new \WP_Error( 'hizzle_store_invalid_identifier', 'Supply exactly one identifier.' );
					}
					if ( in_array( $operation, array( 'create', 'update' ), true ) ) {
						$valid = $this->validate_write_input( $collection, $operation, $args );
						if ( is_wp_error( $valid ) ) {
							return $valid;
						}
					}

					$request = $this->request( $operation, $route, $args );
					if ( 'create' === $operation ) {
						return true === $this->controller->create_item_permissions_check( $request );
					}
					if ( 'update' === $operation ) {
						return true === $this->controller->update_item_permissions_check( $request );
					}
					if ( 'delete' === $operation ) {
						return true === $this->controller->delete_item_permissions_check( $request );
					}
					if ( 'get' === $operation || 'tab' === $operation ) {
						return true === $this->controller->get_item_permissions_check( $request );
					}
					return true === $this->controller->get_items_permissions_check( $request );
				},
				'execute_callback'    => function ( $args = array() ) use ( $operation, $route, $collection ) {
					return $this->execute( $operation, $route, $collection, $args );
				},
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
					'annotations'  => array(
						'readonly'    => ! in_array( $operation, array( 'create', 'update', 'delete' ), true ),
						'destructive' => in_array( $operation, array( 'update', 'delete' ), true ),
					),
				),
			)
		);
	}

	/**
	 * Resolve choices after authorization, or dispatch to the registered endpoint.
	 *
	 * @param string     $operation  Registered collection operation to execute.
	 * @param string     $route      Collection REST path before adding a record or operation suffix.
	 * @param Collection $collection Collection supplying the records and field definitions.
	 * @param array      $args       Validated ability inputs keyed by property name.
	 * @return array|\WP_Error Operation result or an error from the REST endpoint.
	 */
	private function execute( $operation, $route, $collection, $args ) {
		/**
		 * Fires after authorization, before an ability operation is executed.
		 *
		 * @param string     $operation  Collection operation name.
		 * @param string     $route      Collection REST path.
		 * @param Collection $collection Collection supplying the records.
		 * @param array      $args       Validated caller input, before REST parameters are added.
		 */
		do_action( 'hizzle_store_ability_execute', $operation, $route, $collection, $args );

		if ( in_array( $operation, array( 'get', 'delete' ), true ) && ( ! is_array( $args ) || 1 !== count( $args ) ) ) {
			return new \WP_Error( 'hizzle_store_invalid_identifier', 'Supply exactly one identifier.' );
		}
		if ( in_array( $operation, array( 'create', 'update' ), true ) ) {
			$valid = $this->validate_write_input( $collection, $operation, $args );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}

		if ( 'schema' === $operation ) {
			return $this->collection_schema( $collection );
		}
		if ( 'field-options' === $operation ) {
			$prop    = $collection->get_prop( $args['field'] );
			$options = array();
			if ( $prop->is_tokens ) {
				if ( method_exists( $prop, 'get_token_suggestions' ) ) {
					$values = $prop->get_token_suggestions();
				} else {
					// A different plugin can load an older datastore Prop before this library.
					$values = apply_filters( $prop->hook_prefix( 'token_suggestions' ), null, $collection );
					$values = $values ?? $collection->get_all_meta( $prop->name );
				}
				foreach ( $values as $value ) {
					$options[] = array(
						'value' => (string) $value,
						'label' => (string) $value,
					);
				}
			} else {
				foreach ( $prop->get_choices() as $value => $label ) {
					$options[] = array(
						'value' => (string) $value,
						'label' => (string) $label,
					);
				}
			}
			return array( 'options' => $options );
		}
		$request = $this->request( $operation, $route, $args );
		if ( in_array( $operation, array( 'get', 'list', 'create', 'update' ), true ) ) {
			$request->set_param( '_fields', implode( ',', wp_list_pluck( $collection->get_props(), 'name' ) ) );
		}

		/**
		 * Fires with the completed internal REST request, immediately before dispatch.
		 *
		 * The original ability input remains separate from context and _fields.
		 *
		 * @param \WP_REST_Request $request    Internal REST request.
		 * @param string           $operation  Collection operation name.
		 * @param Collection       $collection Collection supplying the records.
		 * @param array            $args       Original validated caller input.
		 */
		do_action( 'hizzle_store_ability_before_rest_request', $request, $operation, $collection, $args );

		$response = rest_do_request( $request );

		/**
		 * Fires after REST dispatch, before errors or data become ability output.
		 *
		 * @param \WP_REST_Response $response   REST response, including error responses.
		 * @param \WP_REST_Request  $request    Internal REST request.
		 * @param string            $operation  Collection operation name.
		 * @param Collection        $collection Collection supplying the records.
		 * @param array             $args       Original validated caller input.
		 */
		do_action( 'hizzle_store_ability_after_rest_request', $response, $request, $operation, $collection, $args );

		if ( $response->is_error() ) {
			return $response->as_error();
		}
		if ( 'delete' === $operation ) {
			return array( 'deleted' => true );
		}
		if ( 'list' === $operation ) {
			$headers = $response->get_headers();
			return array(
				$collection->get_name() => $response->get_data(),
				'total'                 => (int) $headers['X-WP-Total'],
				'total_pages'           => (int) $headers['X-WP-TotalPages'],
			);
		}
		return in_array( $operation, array( 'get', 'create', 'update' ), true ) ? $response->get_data() : array( 'results' => $response->get_data() );
	}

	/**
	 * Keep field exclusions and selector cardinality enforced even for direct callbacks.
	 *
	 * @param Collection $collection Collection whose write schema is authoritative.
	 * @param string     $operation Create or update.
	 * @param array      $args Caller input, with update values separate from selectors.
	 * @return true|\WP_Error Input-shape result; REST owns value and required validation.
	 */
	private function validate_write_input( $collection, $operation, $args ) {
		if ( ! is_array( $args ) ) {
			return new \WP_Error( 'hizzle_store_invalid_fields', 'Supply an object of writable fields.' );
		}
		$fields = $args;
		if ( 'update' === $operation ) {
			$selectors = array_diff_key( $args, array( 'fields' => true ) );
			if ( 1 !== count( $selectors ) || array_diff_key( $selectors, $this->selectors( $collection, 'update' ) ) ) {
				return new \WP_Error( 'hizzle_store_invalid_identifier', 'Supply exactly one identifier and a fields object.' );
			}
			$fields = $args['fields'] ?? null;
			if ( ! is_array( $fields ) || ! $fields ) {
				return new \WP_Error( 'hizzle_store_invalid_fields', 'Supply at least one field to update.' );
			}
		}
		if ( array_diff_key( $fields, $this->write_fields( $collection, $operation ) ) ) {
			return new \WP_Error( 'hizzle_store_invalid_fields', 'Only advertised writable fields may be supplied.' );
		}
		return true;
	}

	/**
	 * Build the REST request used for permissions and execution.
	 *
	 * @param string $operation Collection operation name.
	 * @param string $route     Collection REST path.
	 * @param array  $args      Validated ability input.
	 * @return \WP_REST_Request
	 */
	private function request( $operation, $route, $args ) {
		$url_params = array();
		$fields     = 'update' === $operation ? $args['fields'] : $args;
		if ( 'update' === $operation ) {
			unset( $args['fields'] );
		}
		if ( in_array( $operation, array( 'get', 'delete', 'update' ), true ) && $args ) {
			$key = key( $args );
			if ( 'id' === $key ) {
				$route     .= '/' . (int) $args['id'];
				$url_params = array( 'id' => (int) $args['id'] );
			} else {
				$route     .= '/' . $key . '/' . rawurlencode( $args[ $key ] );
				$url_params = array(
					'hizzle_get_by' => $key,
					'hizzle_value'  => rawurlencode( $args[ $key ] ),
				);
			}
			$args = array();
		} elseif ( 'tab' === $operation && isset( $args['id'], $args['tab_id'] ) ) {
			$route     .= '/' . (int) $args['id'] . '/' . rawurlencode( $args['tab_id'] );
			$url_params = array(
				'id'     => (int) $args['id'],
				'tab_id' => $args['tab_id'],
			);
			$args       = array();
		} elseif ( 'aggregate' === $operation ) {
			$route .= '/aggregate';
		} elseif ( 'schema' === $operation ) {
			$route .= '/collection_schema';
		}
		if ( in_array( $operation, array( 'get', 'list' ), true ) ) {
			$args['context'] = 'edit';
		}
		$method  = array( 'create' => 'POST', 'update' => 'PATCH', 'delete' => 'DELETE' )[ $operation ] ?? 'GET';
		$request = new \WP_REST_Request( $method, $route );
		$request->set_url_params( $url_params );
		if ( in_array( $operation, array( 'create', 'update' ), true ) ) {
			$request->set_body_params( $fields );
			$request->set_query_params( array( 'context' => 'edit' ) );
		} else {
			$request->set_query_params( $args );
		}
		return $request;
	}

	/**
	 * Describe record fields without requiring fields omitted by REST context filters.
	 *
	 * @param Collection $collection Collection supplying the response properties.
	 * @return array Record output schema.
	 */
	private function record_schema( $collection ) {
		$properties = array();
		$schema     = $this->controller->get_item_schema();
		foreach ( $collection->get_props() as $prop ) {
			if ( isset( $schema['properties'][ $prop->name ] ) ) {
				$field                   = $schema['properties'][ $prop->name ];
				$property                = array_intersect_key( $field, array_flip( array( 'type', 'description', 'items', 'properties' ) ) );
				$property['description'] = $prop->get_abilities_description( 'read', $field['description'] ?? '' );
				// Text storage can contain structured values returned by record getters.
				if ( in_array( $prop->type, array( 'TEXT', 'LONGTEXT', 'MEDIUMTEXT', 'TINYTEXT' ), true ) && ! isset( $field['items'] ) && ! isset( $field['properties'] ) ) {
					$property['type'] = array_values( array_unique( array_merge( (array) $property['type'], array( 'array', 'object' ) ) ) );
				}
				$properties[ $prop->name ] = $property;
			}
		}
		return array(
			'type'       => 'object',
			'properties' => $properties,
		);
	}

	/**
	 * Remove REST-only schema attributes while preserving property and definition names.
	 *
	 * @param array $schema JSON schema node.
	 * @return array Schema safe for ability discovery and validation.
	 */
	private static function normalize_schema( $schema ) {
		unset( $schema['validate_callback'], $schema['sanitize_callback'], $schema['arg_options'], $schema['context'], $schema['readonly'] );
		if ( isset( $schema['required'] ) && is_bool( $schema['required'] ) ) {
			unset( $schema['required'] );
		}
		if ( isset( $schema['type'] ) && is_array( $schema['type'] ) ) {
			$types = array_values( array_unique( $schema['type'] ) );
			if ( 1 === count( $types ) ) {
				$schema['type'] = $types[0];
			} else {
				// Keep each complete alternative: adapters may collapse type arrays to a string.
				$alternatives = array();
				foreach ( $types as $type ) {
					$branch         = $schema;
					$branch['type'] = $type;
					unset( $branch['description'], $branch['default'] );
					$alternatives[] = self::normalize_schema( $branch );
				}
				$schema          = array_intersect_key( $schema, array_flip( array( 'description', 'default' ) ) );
				$schema['anyOf'] = $alternatives;
			}
		}
		foreach ( array( 'properties', 'patternProperties', 'definitions', '$defs' ) as $key ) {
			foreach ( $schema[ $key ] ?? array() as $name => $child ) {
				$schema[ $key ][ $name ] = self::normalize_schema( $child );
			}
		}
		foreach ( array( 'items', 'additionalProperties', 'additionalItems', 'not' ) as $key ) {
			if ( isset( $schema[ $key ] ) && is_array( $schema[ $key ] ) ) {
				if ( 'items' === $key && isset( $schema[ $key ][0] ) ) {
					$schema[ $key ] = array_map( array( __CLASS__, 'normalize_schema' ), $schema[ $key ] );
				} else {
					$schema[ $key ] = self::normalize_schema( $schema[ $key ] );
				}
			}
		}
		foreach ( array( 'oneOf', 'anyOf', 'allOf' ) as $key ) {
			foreach ( $schema[ $key ] ?? array() as $index => $child ) {
				$schema[ $key ][ $index ] = self::normalize_schema( $child );
			}
		}
		return $schema;
	}
}
