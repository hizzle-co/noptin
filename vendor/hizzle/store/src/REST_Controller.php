<?php

/**
 * The rest controller for a single collection.
 *
 * @version 1.0.0
 */

namespace Hizzle\Store;

defined( 'ABSPATH' ) || exit;

/**
 * REST_Controller API.
 */
class REST_Controller extends \WP_REST_Controller {

	/**
	 * Contains the admin app routes prefix.
	 *
	 * @var string
	 */
	protected $admin_routes_prefix;

	/**
	 * Loads the class.
	 *
	 * @param string $store_namespace The store's namespace.
	 * @param string $collection The current collection.
	 */
	public function __construct( $store_namespace, $collection ) {
		$this->namespace = $store_namespace . '/v1';
		$this->rest_base = $collection;

		// Set the admin routes prefix.
		$this->admin_routes_prefix = '/' . $store_namespace . '/' . $collection;

		// Register rest routes.
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		Abilities::init( $store_namespace, $collection, $this );

		// Background export cron handlers.
		Export::init();
	}

	/**
	 * Retrieve the collection route using this controller's REST namespace and base.
	 *
	 * @return string Collection REST path, including its leading slash.
	 */
	public function get_collection_route() {
		return '/' . trim( $this->namespace, '/' ) . '/' . trim( $this->rest_base, '/' );
	}

	/**
	 * Retrieves the current store.
	 *
	 * @return Store|null The store, or null if not registered.
	 * @since 1.0.0
	 */
	public function fetch_store() {
		try {
			return Store::instance( substr( $this->namespace, 0, -3 ) );
		} catch ( Store_Exception $e ) {
			return null;
		}
	}

	/**
	 * Retrieves the current collection.
	 *
	 * @return Collection|null The collection, or null if not registered.
	 * @since 1.0.0
	 */
	public function fetch_collection() {
		$store = $this->fetch_store();
		return $store ? $store->get( $this->rest_base ) : null;
	}

	/**
	 * Registers REST routes.
	 *
	 * @since 1.0.0
	 */
	public function register_routes() {

		// Fetch database table.
		$collection = $this->fetch_collection();

		if ( empty( $collection ) ) {
			return;
		}

		$collection_params = $this->get_collection_params();

		// METHODS to CREATE new records, READ the entire collection, or DELETE the entire collection.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(

				// Fetch multiple records.
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $collection_params,
				),

				// Create a new record.
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => $this->get_endpoint_args_for_item_schema( \WP_REST_Server::CREATABLE ),
					'allow_batch'         => array( 'v1' => true ),
				),

				// Bulk update records.
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'bulk_update_items' ),
					'permission_callback' => array( $this, 'bulk_update_items_permissions_check' ),
					'args'                => array_merge(
						array_diff_key(
							$collection_params,
							array(
								'paged'    => true,
								'per_page' => true,
								'offset'   => true,
								'order'    => true,
								'orderby'  => true,
							)
						),
						array(
							'bulk_update' => array(
								'type'        => array( 'object' ),
								'description' => 'The edits to be made to the records.',
								'required'    => true,
							),
						)
					),
				),

				// Bulk delete records.
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_items' ),
					'permission_callback' => array( $this, 'delete_items_permissions_check' ),
					'args'                => array_diff_key(
						$collection_params,
						array(
							'paged'    => true,
							'per_page' => true,
							'offset'   => true,
							'order'    => true,
							'orderby'  => true,
						)
					),
				),

				// Schema.
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		// METHODS to READ, UPDATE and DELETE a single record.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				'args'   => array(
					'id' => array(
						'description' => 'Unique identifier for the object.',
						'type'        => 'integer',
					),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'context' => $this->get_context_param( array( 'default' => 'view' ) ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $this->get_endpoint_args_for_item_schema( \WP_REST_Server::EDITABLE ),
					'allow_batch'         => array( 'v1' => true ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
					'args'                => $collection->is_cpt() ? array(
						'force' => array(
							'default'     => false,
							'type'        => 'boolean',
							'description' => 'Whether to bypass trash and force deletion.',
						),
					) : array(),
					'allow_batch'         => array( 'v1' => true ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		// METHODS to READ a record's overview.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/overview',
			array(
				'args'   => array(
					'id' => array(
						'description' => 'Unique identifier for the object.',
						'type'        => 'integer',
					),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item_overview' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'context' => $this->get_context_param( array( 'default' => 'view' ) ),
					),
				),
				'schema' => '__return_empty_array',
			)
		);

		// METHODS to perform remote actions.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/remote-action/(?P<action>[a-zA-Z0-9_-]+)',
			array(
				'args'   => array(
					'id'     => array(
						'description' => 'Unique identifier for the object.',
						'type'        => 'integer',
					),
					'action' => array(
						'description' => 'Unique identifier for the action.',
						'type'        => 'string',
					),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'remote_action' ),
					'permission_callback' => array( $this, 'remote_action_permissions_check' ),
					'args'                => array(
						'context' => $this->get_context_param( array( 'default' => 'edit' ) ),
					),
					'allow_batch'         => array( 'v1' => true ),
				),
				'schema' => '__return_empty_array',
			)
		);

		// Allow operations by other unique keys.
		if ( ! empty( $collection->keys['unique'] ) ) {
			$keys = implode( '|', $collection->keys['unique'] );

			// METHODS to READ, UPDATE and DELETE a single record.
			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base . '/(?P<hizzle_get_by>(' . $keys . '))/(?P<hizzle_value>[^/]+)',
				array(
					'args'   => array(
						'hizzle_get_by' => array(
							'description' => 'Unique field to search by.',
							'type'        => 'string',
							'enum'        => $collection->keys['unique'],
						),
						'hizzle_value'  => array(
							'description' => 'URL encoded value to search for.',
							'type'        => array( 'string', 'integer' ),
						),
					),
					array(
						'methods'             => \WP_REST_Server::READABLE,
						'callback'            => array( $this, 'get_item' ),
						'permission_callback' => array( $this, 'get_item_permissions_check' ),
						'args'                => array(
							'context' => $this->get_context_param( array( 'default' => 'view' ) ),
						),
					),
					array(
						'methods'             => \WP_REST_Server::EDITABLE,
						'callback'            => array( $this, 'update_item' ),
						'permission_callback' => array( $this, 'update_item_permissions_check' ),
						'args'                => $this->get_endpoint_args_for_item_schema( \WP_REST_Server::EDITABLE ),
						'allow_batch'         => array( 'v1' => true ),
					),
					array(
						'methods'             => \WP_REST_Server::DELETABLE,
						'callback'            => array( $this, 'delete_item' ),
						'permission_callback' => array( $this, 'delete_item_permissions_check' ),
						'args'                => $collection->is_cpt() ? array(
							'force' => array(
								'default'     => false,
								'type'        => 'boolean',
								'description' => 'Whether to bypass trash and force deletion.',
							),
						) : array(),
						'allow_batch'         => array( 'v1' => true ),
					),
					'schema' => array( $this, 'get_public_item_schema' ),
				)
			);
		}

		// Method to retrieve the data schema.
		$tabs = array_filter(
			$this->get_record_tabs(),
			function ( $tab ) {
				return ! empty( $tab['callback'] );
			}
		);

		if ( ! empty( $tabs ) ) {
			$keys = implode( '|', array_keys( $tabs ) );

			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base . '/(?P<id>[\d]+)/(?P<tab_id>(' . $keys . '))/',
				array(
					'args'   => array(
						'id'     => array(
							'description' => 'Unique identifier for the object.',
							'type'        => 'integer',
						),
						'tab_id' => array(
							'description' => 'Unique identifier for the matched tab id.',
							'type'        => 'string',
						),
					),
					array(
						'methods'             => \WP_REST_Server::READABLE,
						'callback'            => array( $this, 'get_item_tab_content' ),
						'permission_callback' => array( $this, 'get_item_permissions_check' ),
					),
					'schema' => '__return_empty_array',
				)
			);
		}

		// METHOD to deal with batch operations.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/batch',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'batch_items' ),
					'permission_callback' => array( $this, 'batch_items_permissions_check' ),
					'args'                => $this->get_endpoint_args_for_item_schema( \WP_REST_Server::EDITABLE ),
					'allow_batch'         => array( 'v1' => true ),
				),
				'schema' => array( $this, 'get_public_batch_schema' ),
			)
		);

		// Method to aggregate data.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/aggregate',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'aggregate_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array_merge(
						array_diff_key(
							$collection_params,
							array(
								'paged'    => true,
								'per_page' => true,
								'offset'   => true,
								'order'    => true,
								'orderby'  => true,
							)
						),
						array(
							'aggregate'    => array(
								'type'        => array( 'object' ),
								'description' => 'column => function array of columns to aggregate.',
								'required'    => true,
							),
							'groupby'      => array(
								'type'        => array( 'string', 'array', 'object' ),
								'description' => 'Optional. Columns to group results by.',
							),
							'extra_fields' => array(
								'type'        => array( 'string', 'array' ),
								'description' => 'Optional. Extra fields to include in the response.',
							),
						)
					),
				),
				'schema' => '__return_empty_array',
			)
		);

		// Method to retrieve the data schema.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/collection_schema',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_collection_table_schema' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
				'schema' => '__return_empty_array',
			)
		);
	}

	/**
	 * Retrieves an object.
	 *
	 * @param  \WP_REST_Request|int $request Request object or object ID.
	 * @return Record|null Data object or null.
	 */
	protected function get_object( $request ) {
		$collection = $this->fetch_collection();

		// Abort if the collection is non-existent.
		if ( empty( $collection ) ) {
			return null;
		}

		if ( is_numeric( $request ) ) {
			$id = (int) $request;
		} elseif ( isset( $request['id'] ) ) {
			$id = (int) $request['id'];
		} elseif ( isset( $request['hizzle_get_by'] ) && isset( $request['hizzle_value'] ) ) {
			$id = $collection->get_id_by_prop( $request['hizzle_get_by'], rawurldecode( $request['hizzle_value'] ) );
		} else {
			return null;
		}

		if ( false === $id ) {
			return null;
		}

		// Fetch the object.
		try {
			return $collection->get( $id );
		} catch ( Store_Exception $e ) {
			return null;
		}
	}

	/**
	 * Save an object data.
	 *
	 * @since  1.0.0
	 * @param  \WP_REST_Request $request  Full details about the request.
	 * @param  bool            $creating If is creating a new object.
	 * @return Record|\WP_Error
	 */
	protected function save_object( $request, $creating = false ) {

		try {
			$object = $this->prepare_item_for_database( $request, $creating );

			if ( is_wp_error( $object ) ) {
				return $object;
			}

			$result = $object->save();

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			return $this->get_object( $object->get_id() );
		} catch ( Store_Exception $e ) {
			return new \WP_Error( $e->getErrorCode(), $e->getMessage(), $e->getErrorData() );
		}
	}

	/**
	 * Check if a given request has access to read items.
	 *
	 * @param  \WP_REST_Request $request Full details about the request.
	 * @return \WP_Error|boolean
	 */
	public function get_items_permissions_check( $request ) {
		if ( ! $this->check_record_permissions( 'read' ) ) {
			return new \WP_Error( 'hizzle_rest_cannot_view', 'Sorry, you cannot list resources.', array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * Check if a given request has access to create an item.
	 *
	 * @param  \WP_REST_Request $request Full details about the request.
	 * @return \WP_Error|boolean
	 */
	public function create_item_permissions_check( $request ) {
		if ( ! $this->check_record_permissions( 'create' ) ) {
			return new \WP_Error( 'hizzle_rest_cannot_create', 'Sorry, you are not allowed to create resources.', array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * Checks bulk editing access while preserving legacy route permission gates.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function bulk_update_items_permissions_check( $request ) {
		$collection = $this->fetch_collection();
		if ( $collection && empty( $collection->capabilities ) ) {
			// Existing routes used the create gate (publish_posts for post collections).
			// Keep that contract; individual updates still enforce object permissions.
			return $this->create_item_permissions_check( $request );
		}
		if ( ! $this->check_record_permissions( 'bulk_edit' ) ) {
			return new \WP_Error( 'hizzle_rest_cannot_edit', 'Sorry, you are not allowed to edit resources.', array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	/**
	 * Authorizes batch access; each requested operation is checked separately.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function batch_items_permissions_check( $request ) {
		$collection = $this->fetch_collection();
		if ( $collection && empty( $collection->capabilities ) ) {
			return $this->create_item_permissions_check( $request );
		}

		// Collection readers may submit mixed batches and receive per-action errors.
		// A writer without read access may still perform an explicitly granted action.
		$read = $this->get_items_permissions_check( $request );
		if ( ! is_wp_error( $read ) && false !== $read && null !== $read ) {
			return true;
		}
		foreach ( array( 'create', 'import', 'update', 'bulk_update', 'delete' ) as $action ) {
			if ( $request->get_param( $action ) && $this->check_batch_operation_permission( $action ) ) {
				return true;
			}
		}
		return new \WP_Error( 'hizzle_rest_cannot_edit', 'Sorry, you are not allowed to perform this batch operation.', array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Checks one batch operation independently of other requested operations.
	 *
	 * @param string $action Batch operation.
	 * @return bool
	 */
	protected function check_batch_operation_permission( $action ) {
		$contexts = array(
			'create'      => 'create',
			'import'      => 'create',
			'update'      => 'bulk_edit',
			'bulk_update' => 'bulk_edit',
			'delete'      => 'delete_multiple',
		);
		return isset( $contexts[ $action ] ) && $this->check_record_permissions( $contexts[ $action ] );
	}

	/**
	 * Formats a failed batch item using the shared batch response contract.
	 *
	 * @param \WP_Error $error Operation error.
	 * @return array
	 */
	protected function prepare_batch_error_response( $error ) {
		return array(
			'is_error' => true,
			'data'     => array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'data'    => $error->get_error_data(),
			),
		);
	}

	/**
	 * Check if a given request has access to read an item.
	 *
	 * @param  \WP_REST_Request $request Full details about the request.
	 * @return \WP_Error|boolean
	 */
	public function get_item_permissions_check( $request ) {
		$collection = $this->fetch_collection();

		// Check collection access before looking up a non-post record. Otherwise
		// the response reveals whether an inaccessible record exists.
		if ( ! $collection || ( empty( $collection->post_type ) && ! $this->check_record_permissions( 'read' ) ) ) {
			return new \WP_Error( 'hizzle_rest_cannot_view', 'Sorry, you cannot view this resource.', array( 'status' => rest_authorization_required_code() ) );
		}

		$object = $this->get_object( $request );

		if ( $object && $object->exists() && ! $this->check_record_permissions( 'read', $object->get_id() ) ) {
			return new \WP_Error( 'hizzle_rest_cannot_view', 'Sorry, you cannot view this resource.', array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * Check if a given request has access to update an item.
	 *
	 * @param  \WP_REST_Request $request Full details about the request.
	 * @return \WP_Error|boolean
	 */
	public function update_item_permissions_check( $request ) {
		return $this->check_item_write_permissions( $request, 'edit' );
	}

	/**
	 * Authorizes existing-record actions independently from definition edits.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function remote_action_permissions_check( $request ) {
		$collection = $this->fetch_collection();
		if ( $collection && empty( $collection->capabilities ) ) {
			// Preserve existing controller overrides and the edit filter context.
			return $this->update_item_permissions_check( $request );
		}
		return $this->check_item_write_permissions( $request, 'remote_action' );
	}

	/**
	 * Checks collection access before looking up a record for a write operation.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @param string $context Operation context.
	 * @return bool|\WP_Error
	 */
	protected function check_item_write_permissions( $request, $context ) {
		$collection = $this->fetch_collection();

		if ( ! $collection || ( empty( $collection->post_type ) && ! $this->check_record_permissions( $context ) ) ) {
			return new \WP_Error( 'hizzle_rest_cannot_edit', 'Sorry, you are not allowed to edit this resource.', array( 'status' => rest_authorization_required_code() ) );
		}

		$object = $this->get_object( $request );

		if ( $object && $object->exists() && ! $this->check_record_permissions( $context, $object->get_id() ) ) {
			return new \WP_Error( 'hizzle_rest_cannot_edit', 'Sorry, you are not allowed to edit this resource.', array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * Check if a given request has access to delete an item.
	 *
	 * @param  \WP_REST_Request $request Full details about the request.
	 * @return bool|\WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		$collection = $this->fetch_collection();

		if ( ! $collection || ( empty( $collection->post_type ) && ! $this->check_record_permissions( 'delete' ) ) ) {
			return new \WP_Error( 'hizzle_rest_cannot_delete', 'Sorry, you are not allowed to delete this resource.', array( 'status' => rest_authorization_required_code() ) );
		}

		$object = $this->get_object( $request );

		if ( $object && $object->exists() && ! $this->check_record_permissions( 'delete', $object->get_id() ) ) {
			return new \WP_Error( 'hizzle_rest_cannot_delete', 'Sorry, you are not allowed to delete this resource.', array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * Check if a given request has access to delete multiple items.
	 *
	 * @return bool|\WP_Error
	 */
	public function delete_items_permissions_check() {
		if ( ! $this->check_record_permissions( 'delete_multiple' ) ) {
			return new \WP_Error( 'hizzle_rest_cannot_delete', 'Sorry, you cannot delete resources.', array( 'status' => rest_authorization_required_code() ) );
		}

		return true;
	}

	/**
	 * Check permissions of posts on REST API.
	 *
	 * @since 1.0.0
	 * @param string $context   Request context.
	 * @param int    $object_id Post ID.
	 * @return bool
	 */
	public function check_record_permissions( $context = 'read', $object_id = 0 ) {
		$collection = $this->fetch_collection();

		if ( empty( $collection ) ) {
			return false;
		}

		// Bulk edit and bulk delete inherit their corresponding item permission.
		$operation  = array(
			'batch'           => 'edit',
			'bulk_edit'       => 'edit',
			'delete_multiple' => 'delete',
		);
		$capability = $collection->capabilities[ $context ] ?? $collection->capabilities[ $operation[ $context ] ?? $context ] ?? null;

		if ( empty( $collection->post_type ) ) {
			return current_user_can( $capability ?: $collection->capabillity );
		}

		// Preserve WordPress object restrictions when adding a granular post capability.
		if ( $capability && ! current_user_can( $capability ) ) {
			return false;
		}

		$contexts = array(
			'read'            => 'read_private_posts',
			'create'          => 'publish_posts',
			'edit'            => 'edit_post',
			'delete'          => 'delete_post',
			'delete_multiple' => 'delete_others_posts',
			'batch'           => 'edit_others_posts',
			'bulk_edit'       => 'publish_posts', // Preserve the legacy query-wide gate; each record must also be editable.
			'remote_action'   => 'edit_post',
		);

		if ( 'revision' === $collection->post_type ) {
			$permission = false;
		} else {
			$cap              = $contexts[ $context ];
			$post_type_object = get_post_type_object( $collection->post_type );
			$permission       = current_user_can( $post_type_object->cap->$cap, $object_id );
		}

		return apply_filters( 'hizzle_store_rest_check_permissions', $permission, $context, $object_id, $collection->post_type, $this );
	}

	/**
	 * Retrieves a collection of items.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_items( $request ) {
		$collection = $this->fetch_collection();

		if ( rest_sanitize_boolean( $request['background_export'] ?? false ) ) {
			$store_namespace = substr( $this->namespace, 0, -3 );

			$email = $request['email'];
			if ( empty( $email ) || ! is_email( $email ) ) {
				$user  = wp_get_current_user();
				$email = $user->user_email;
			}

			Export::queue( $store_namespace, $this->rest_base, $request->get_params(), $email );
			return rest_ensure_response( array() );
		}

		try {
			$query = $collection->query( $request->get_params() );
		} catch ( Store_Exception $e ) {
			return new \WP_Error( $e->getErrorCode(), $e->getMessage(), $e->getErrorData() );
		}

		$items = array();

		foreach ( $query->get_results() as $item ) {
			$data    = $this->prepare_item_for_response( $item, $request );
			$items[] = $this->prepare_response_for_collection( $data );
		}

		$response = rest_ensure_response(
			apply_filters(
				$this->prefix_hook( 'get_collection_items' ),
				$items,
				$query,
				$request,
				$this
			)
		);

		// Add headers.
		return $this->add_pagination_headers( $query, $response, $request );
	}

	/**
	 * Adds pagination info.
	 *
	 * @since 1.0.0
	 *
	 * @param \Hizzle\Store\Query $query The query object.
	 * @param \WP_REST_Response $response The response object.
	 * @param \WP_REST_Request $request The request object.
	 */
	protected function add_pagination_headers( $query, $response, $request ) {

		$per_page = (int) $query->query_vars['per_page'];
		$total    = (int) $query->get_total();
		$paged    = (int) $query->query_vars['page'];

		$max_pages = $total > 0 && $per_page > 0 ? ceil( $total / $per_page ) : 1;

		// Add headers.
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', $max_pages );

		$request_params = $request->get_query_params();
		$collection_url = rest_url( $this->namespace . '/' . $this->rest_base );
		$base           = add_query_arg( urlencode_deep( $request_params ), $collection_url );

		if ( $paged > 1 ) {
			$prev_page = $paged - 1;

			if ( $prev_page > $max_pages ) {
				$prev_page = $max_pages;
			}

			$prev_link = add_query_arg( 'paged', $prev_page, $base );
			$response->link_header( 'prev', $prev_link );
		}

		if ( $max_pages > $paged ) {
			$next_page = $paged + 1;
			$next_link = add_query_arg( 'paged', $next_page, $base );
			$response->link_header( 'next', $next_link );
		}

		return $response;
	}

	/**
	 * Retrieves one item from the collection.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_item( $request ) {
		$object = $this->get_object( $request );

		if ( is_wp_error( $object ) ) {
			return $object;
		}

		if ( ! $object || ! $object->exists() ) {
			return new \WP_Error( $this->prefix_hook( 'not_found' ), 'Record not found.', array( 'status' => 400 ) );
		}

		$data = $this->prepare_item_for_response( $object, $request );

		return rest_ensure_response( $data );
	}

	/**
	 * Retrieves one item overview from the collection.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_item_overview( $request ) {
		$object = $this->get_object( $request );

		if ( is_wp_error( $object ) ) {
			return $object;
		}

		if ( ! $object || ! $object->exists() ) {
			return new \WP_Error( $this->prefix_hook( 'not_found' ), 'Record not found.', array( 'status' => 404 ) );
		}

		return rest_ensure_response(
			array_values(
				apply_filters(
					$this->prefix_hook( 'get_record_overview' ),
					$object->get_overview(),
					$object,
					$request,
					$this
				)
			)
		);
	}

	/**
	 * Returns a tab's content.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_item_tab_content( $request ) {
		// Make sure we have a valid record.
		$object = $this->get_object( $request );

		if ( is_wp_error( $object ) ) {
			return $object;
		}

		if ( ! $object || ! $object->exists() ) {
			return new \WP_Error( $this->prefix_hook( 'not_found' ), 'Record not found.', array( 'status' => 404 ) );
		}

		// Make sure we have a valid tab.
		$tab_id   = $request['tab_id'];
		$all_tabs = $this->get_record_tabs();

		if ( ! isset( $all_tabs[ $tab_id ] ) ) {
			return new \WP_Error( $this->prefix_hook( 'not_found' ), 'Tab not found.', array( 'status' => 404 ) );
		}

		if ( empty( $all_tabs[ $tab_id ]['callback'] ) ) {
			return new \WP_Error( $this->prefix_hook( 'not_found' ), 'Tab callback not found.', array( 'status' => 404 ) );
		}

		// Return the tab's content.
		return rest_ensure_response( call_user_func( $all_tabs[ $tab_id ]['callback'], $request ) );
	}

	/**
	 * Performs a remote action on an object.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function remote_action( $request ) {
		$object = $this->get_object( $request );

		if ( is_wp_error( $object ) ) {
			return $object;
		}

		if ( ! $object || ! $object->exists() ) {
			return new \WP_Error( $this->prefix_hook( 'not_found' ), 'Record not found.', array( 'status' => 404 ) );
		}

		$action = $request['action'];
		$method = 'do_' . $action;

		if ( ! method_exists( $object, $method ) ) {
			return new \WP_Error( $this->prefix_hook( 'not_found' ), 'Action not found.', array( 'status' => 400 ) );
		}

		$result = $object->$method( $request );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$data = $this->prepare_item_for_response( $object, $request );

		return rest_ensure_response(
			array(
				'result' => $result,
				'record' => $data,
			)
		);
	}

	/**
	 * Creates one item from the collection.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function create_item( $request ) {
		$permission = $this->create_item_permissions_check( $request );
		if ( is_wp_error( $permission ) || false === $permission || null === $permission ) {
			return is_wp_error( $permission ) ? $permission : new \WP_Error( 'hizzle_rest_forbidden', 'Sorry, you are not allowed to perform this operation.', array( 'status' => rest_authorization_required_code() ) );
		}

		if ( ! empty( $request['id'] ) ) {
			/* translators: %s: rest base */
			return new \WP_Error( "hizzle_rest_{$this->rest_base}_exists", sprintf( 'Cannot create existing %s.', $this->rest_base ), array( 'status' => 400 ) );
		}

		$object = $this->save_object( $request, true );

		if ( is_wp_error( $object ) ) {
			return $object;
		}

		if ( ! $object || ! $object->exists() ) {
			return new \WP_Error( "hizzle_rest_{$this->rest_base}_create_failed", 'Creating resource failed.', array( 'status' => 500 ) );
		}

		try {
			$this->update_additional_fields_for_object( $object, $request );

			// Fires after a single object is created or updated via the REST API.
			do_action( 'hizzle_rest_insert_object_' . $this->get_normalized_rest_base(), $object, $request, true );
		} catch ( Store_Exception $e ) {
			$object->delete();
			return new \WP_Error( $e->getErrorCode(), $e->getMessage(), $e->getErrorData() );
		}

		$request->set_param( 'context', $request['context'] ?? 'edit' );
		$response = $this->prepare_item_for_response( $object, $request );
		$response = rest_ensure_response( $response );
		$response->set_status( 201 );
		$response->header( 'Location', rest_url( sprintf( '/%s/%s/%d', $this->namespace, $this->rest_base, $object->get_id() ) ) );

		return $response;
	}

	/**
	 * Bulk updates a collection of items.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function bulk_update_items( $request ) {
		$permission = $this->bulk_update_items_permissions_check( $request );
		if ( is_wp_error( $permission ) || false === $permission || null === $permission ) {
			return is_wp_error( $permission ) ? $permission : new \WP_Error( 'hizzle_rest_forbidden', 'Sorry, you are not allowed to perform this operation.', array( 'status' => rest_authorization_required_code() ) );
		}

		$collection = $this->fetch_collection();
		$response   = array();

		try {
			// Prepare params.
			$params    = $request->get_params();
			$to_update = $params['bulk_update'];
			unset( $params['bulk_update'] );

			// Get the items to update.
			$query = $collection->query( $params );

			// Loop through the items and update them.
			foreach ( $query->get_results() as $item ) {
				if ( ! $this->check_record_permissions( 'edit', $item->get_id() ) ) {
					$response[ $item->get_id() ] = array(
						'error'   => 'hizzle_rest_cannot_edit',
						'message' => 'Sorry, you are not allowed to edit this resource.',
						'status'  => rest_authorization_required_code(),
					);
					continue;
				}

				$item->set_props( $to_update );
				$result = $item->save();

				if ( is_wp_error( $result ) ) {
					$response[ $item->get_id() ] = array(
						'error'   => $result->get_error_code(),
						'message' => $result->get_error_message(),
					);
				} else {
					$response[ $item->get_id() ] = array(
						'success' => true,
						'message' => 'Record updated successfully.',
					);
				}
			}
		} catch ( Store_Exception $e ) {
			return new \WP_Error( $e->getErrorCode(), $e->getMessage(), $e->getErrorData() );
		}

		return rest_ensure_response( $response );
	}

	/**
	 * Updates one item from the collection.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function update_item( $request ) {
		$permission = $this->update_item_permissions_check( $request );
		if ( is_wp_error( $permission ) || false === $permission || null === $permission ) {
			return is_wp_error( $permission ) ? $permission : new \WP_Error( 'hizzle_rest_forbidden', 'Sorry, you are not allowed to perform this operation.', array( 'status' => rest_authorization_required_code() ) );
		}

		$object = $this->get_object( $request );

		if ( is_wp_error( $object ) ) {
			return $object;
		}

		if ( ! $object || ! $object->exists() ) {
			return new \WP_Error( $this->prefix_hook( 'not_found' ), 'Record not found.', array( 'status' => 400 ) );
		}

		$object = $this->save_object( $request, false );

		if ( is_wp_error( $object ) ) {
			return $object;
		}

		try {
			$this->update_additional_fields_for_object( $object, $request );

			// Fires after a single object is created or updated via the REST API.
			do_action( 'hizzle_rest_insert_object_' . $this->get_normalized_rest_base(), $object, $request, false );
		} catch ( Store_Exception $e ) {
			return new \WP_Error( $e->getErrorCode(), $e->getMessage(), $e->getErrorData() );
		}

		$request->set_param( 'context', $request['context'] ?? 'edit' );
		$response = $this->prepare_item_for_response( $object, $request );
		return rest_ensure_response( $response );
	}

	/**
	 * Deletes one item from the collection.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function delete_item( $request ) {
		$permission = $this->delete_item_permissions_check( $request );
		if ( is_wp_error( $permission ) || false === $permission || null === $permission ) {
			return is_wp_error( $permission ) ? $permission : new \WP_Error( 'hizzle_rest_forbidden', 'Sorry, you are not allowed to perform this operation.', array( 'status' => rest_authorization_required_code() ) );
		}

		$object = $this->get_object( $request );
		$force  = isset( $request['force'] ) ? (bool) $request['force'] : false;

		if ( is_wp_error( $object ) ) {
			return $object;
		}

		if ( empty( $object ) || ! $object->exists() ) {
			return new \WP_Error( $this->prefix_hook( 'not_found' ), 'Record not found.', array( 'status' => 404 ) );
		}

		$deleted = $object->delete( $force );
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}
		if ( false === $deleted ) {
			return new \WP_Error( 'hizzle_delete_failed', 'Could not delete the record.', array( 'status' => 500 ) );
		}

		return new \WP_REST_Response( true, 204 );
	}

	/**
	 * Deletes a collection of items.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function delete_items( $request ) {
		$collection = $this->fetch_collection();

		try {
			$params = $request->get_params();

			$deleted = empty( $params ) ? $collection->delete_all() : $collection->delete_where( $params );
			if ( is_wp_error( $deleted ) ) {
				return $deleted;
			}
		} catch ( Store_Exception $e ) {
			return new \WP_Error( $e->getErrorCode(), $e->getMessage(), $e->getErrorData() );
		}

		return new \WP_REST_Response( true, 204 );
	}

	/**
	 * Prepares one item for create or update operation.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Request object.
	 * @param  bool            $creating If is creating a new object.
	 * @return Record|\WP_Error The prepared item, or WP_Error object on failure.
	 */
	protected function prepare_item_for_database( $request, $creating = false ) {
		$record = $this->get_object( $creating ? 0 : $request );

		if ( is_wp_error( $record ) ) {
			return $record;
		}

		if ( empty( $record ) ) {
			return new \WP_Error( $this->prefix_hook( 'not_found' ), 'Record not found.', array( 'status' => 400 ) );
		}

		foreach ( array_keys( $this->get_endpoint_args_for_item_schema( \WP_REST_Server::CREATABLE ) ) as $arg ) {
			if ( isset( $request[ $arg ] ) ) {

				// Special handling for metadata.
				if ( 'metadata' === $arg ) {
					$metadata = is_array( $request[ $arg ] ) ? $request[ $arg ] : array();

					foreach ( $metadata as $key => $value ) {
						if ( '' === $value ) {
							$record->remove_meta( $key );
						} else {
							$record->update_meta( $key, $value );
						}
					}

					continue;
				}

				$record->set( $arg, $request[ $arg ] );
			}
		}

		// Add exception for date_created.
		if ( isset( $request['date_created'] ) ) {
			$record->set( 'date_created', strtotime( $request['date_created'] ) );
		}

		return $record;
	}

	/**
	 * Prepares the item for the REST response.
	 *
	 * @since 1.0.0
	 *
	 * @param Record           $item    WordPress representation of the item.
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function prepare_item_for_response( $item, $request ) {
		$fields = $this->get_fields_for_response( $request );
		$data   = array();

		$known_fields = array_unique(
			array_merge(
				array( 'id', 'hizzlewp_actions' ),
				wp_list_pluck( $item->get_collection()->get_props(), 'name' )
			)
		);

		foreach ( $known_fields as $key ) {
			if ( rest_is_field_included( $key, $fields ) ) {
				$context = $request['context'] ?? 'view';
				// Exports use editable values, then normalize them for spreadsheet cells.
				$value   = $item->get( $key, 'export' === $context ? 'edit' : $context );

				// Edit getters serialize metadata for database writes; REST returns structured data.
				if ( 'metadata' === $key && is_string( $value ) ) {
					$value = json_decode( $value, true ) ?: array();
				}

				// If value is a date, convert it to the ISO8601 format.
				if ( $value instanceof \DateTime ) {
					$value = $value->format( 'Y-m-d\TH:i:sP' );

					// If value contains 00:00:00, remove the time.
					if ( false !== strpos( $value, '00:00:00' ) ) {
						$value = substr( $value, 0, 10 );
					}
				}

				// Normalize values when exporting.
				if ( 'export' === $context ) {
					$value = Export::prepare_value( $value );
				} elseif ( 'edit' !== $context && is_callable( array( $item, "get_formatted_{$key}" ) ) ) {
					$value = array(
						'raw'      => $value,
						'rendered' => $item->{"get_formatted_{$key}"}(),
					);
				}

				$data[ $key ] = $value;
			}
		}

		$context = ! empty( $request['context'] ) ? $request['context'] : 'view';
		$data    = $this->add_additional_fields_to_object( $data, $request );
		$data    = $this->filter_response_by_context( $data, $context );

		// Wrap the data in a response object.
		$response = rest_ensure_response( $data );

		if ( rest_is_field_included( '_links', $fields ) ) {
			$links = $this->prepare_links( $item, $request );
			$response->add_links( $links );
		}

		/**
		 * Filters the data for a REST API response.
		 *
		 */
		return apply_filters( "hizzle_store_rest_prepare_{$this->namespace}_{$this->rest_base}", $response, $item, $request );
	}

	/**
	 * Prepare links for the request.
	 *
	 * @param Record           $record  Record data.
	 * @param \WP_REST_Request $request Request object.
	 * @return array                    Links for the given post.
	 */
	protected function prepare_links( $record, $request ) {
		$links = array(
			'self'              => array(
				'href' => rest_url( sprintf( '/%s/%s/%d', $this->namespace, $this->rest_base, $record->get_id() ) ),
			),
			'collection'        => array(
				'href' => rest_url( sprintf( '/%s/%s', $this->namespace, $this->rest_base ) ),
			),
			'aggregate'         => array(
				'href' => rest_url( sprintf( '/%s/%s/aggregate', $this->namespace, $this->rest_base ) ),
			),
			'collection_schema' => array(
				'href' => rest_url( sprintf( '/%s/%s/collection_schema', $this->namespace, $this->rest_base ) ),
			),
		);

		// Add tab links.
		foreach ( array_keys( $this->get_record_tabs() ) as $tab ) {
			$links[ $tab ] = array(
				'href' => rest_url( sprintf( '/%s/%s/%d/content/%s', $this->namespace, $this->rest_base, $record->get_id(), $tab ) ),
			);
		}

		// TODO: Add links to related objects.
		return $links;
	}

	/**
	 * Retrieves the query params for the collections.
	 *
	 * @since 1.0.0
	 *
	 * @return array Query parameters for the collection.
	 */
	public function get_collection_params() {

		$params     = parent::get_collection_params();
		$collection = $this->fetch_collection();

		if ( $collection ) {
			$params = array_merge( $params, $collection->get_query_schema() );
		}

		// Filter collection parameters.
		return apply_filters( "hizzle_rest_{$this->namespace}_{$this->rest_base}_collection_params", $params, $this );
	}

	/**
	 * Add a validated response context to record creation and update arguments.
	 *
	 * @param string $method HTTP method used by the endpoint.
	 * @return array Record endpoint arguments.
	 */
	public function get_endpoint_args_for_item_schema( $method = \WP_REST_Server::CREATABLE ) {
		$args = parent::get_endpoint_args_for_item_schema( $method );

		$args['context'] = $this->get_context_param( array( 'default' => 'edit' ) );
		return $args;
	}

	/**
	 * Retrieves the item's schema, conforming to JSON Schema.
	 *
	 * @since 1.0.0
	 *
	 * @return array Item schema data.
	 */
	public function get_item_schema() {
		$collection = $this->fetch_collection();
		$schema     = $collection ? $collection->get_rest_schema() : array();

		if ( isset( $schema['properties'] ) ) {
			$schema['properties']['hizzlewp_actions'] = array(
				'description' => 'HizzleWP Actions',
				'type'        => 'array',
				'context'     => array( 'view' ),
			);
		}

		return $this->add_additional_fields_schema( $schema );
	}

	/**
	 * Bulk create, update and delete items.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Of WP_Error or WP_REST_Response.
	 */
	public function batch_items( $request ) {
		$permission = $this->batch_items_permissions_check( $request );
		if ( is_wp_error( $permission ) || false === $permission || null === $permission ) {
			return is_wp_error( $permission ) ? $permission : new \WP_Error( 'hizzle_rest_forbidden', 'Sorry, you are not allowed to perform this operation.', array( 'status' => rest_authorization_required_code() ) );
		}

		/**
		 * REST Server
		 *
		 * @var \WP_REST_Server $wp_rest_server
		 */
		global $wp_rest_server;

		// Prepare items and total.
		$items = array();
		$total = 0;

		foreach ( array( 'create', 'update', 'delete', 'import' ) as $action ) {
			$action_items = $request->get_param( $action );

			if ( ! empty( $action_items ) && is_array( $action_items ) ) {
				$items[ $action ] = $action_items;
				$total           += count( $action_items );
			}
		}

		// Check batch limit.
		$limit = apply_filters( $this->prefix_hook( 'batch_items_limit' ), 100, $this->get_normalized_rest_base() );

		if ( $total > $limit ) {
			return new \WP_Error( $this->prefix_hook( 'request_entity_too_large' ), sprintf( 'Unable to accept more than %s items for this request.', $limit ), array( 'status' => 413 ) );
		}

		$responses = array();

		// Is the user updating all items matching a query?
		$bulk_update = $request->get_param( 'bulk_update' );
		$collection  = $this->fetch_collection();

		if ( ! empty( $bulk_update ) && ! empty( $collection->capabilities ) && ! $this->check_batch_operation_permission( 'bulk_update' ) ) {
			// Do not resolve a query or expand its records for an unauthorized update.
			$responses['update'][] = $this->prepare_batch_error_response( new \WP_Error( 'hizzle_rest_cannot_edit', 'Sorry, you are not allowed to edit resources.', array( 'status' => rest_authorization_required_code() ) ) );
		} elseif ( ! empty( $bulk_update ) ) {
			$items['update'] = isset( $items['update'] ) ? $items['update'] : array();

			try {
				// Get the items to update.
				$query = $collection->query( $bulk_update['query'] );

				// Prepare the edits to be made to the items.
				$merge = $bulk_update['merge'];

				// Loop through the items and prepare the edits.
				foreach ( $query->get_results() as $item ) {
					$items['update'][] = array_merge(
						$merge,
						array( 'id' => $item->get_id() )
					);
				}
			} catch ( Store_Exception $e ) {
				noptin_error_log( $e->getMessage() );
			}
		}

		// Process the batches.
		foreach ( $items as $action => $action_items ) {
			if ( ! isset( $responses[ $action ] ) ) {
				$responses[ $action ] = array();
			}

			$method    = "{$action}_batch_item";
			$skip_data = 'update' === $action && ! empty( $bulk_update );

			// Scope the operation to this batch, including nested requests and failures.
			$flag_key             = $collection->get_full_name() . '_batch_action';
			$had_flag             = array_key_exists( $flag_key, $GLOBALS );
			$previous_flag        = $GLOBALS[ $flag_key ] ?? null;
			$GLOBALS[ $flag_key ] = $action;

			try {
				$action_error = null;
				if ( ! empty( $collection->capabilities ) && ! $this->check_batch_operation_permission( $action ) ) {
					$action_error = new \WP_Error( 'hizzle_rest_cannot_edit', 'Sorry, you are not allowed to perform this batch operation.', array( 'status' => rest_authorization_required_code() ) );
				}

				// Denied operations return errors without running import hooks or callbacks.
				foreach ( $action_items as $item ) {

					// Process the item.
					$response = $action_error ?: rest_ensure_response( $this->$method( $request, $item ) );

					// Check for errors.
					if ( is_wp_error( $response ) ) {
						$responses[ $action ][] = $this->prepare_batch_error_response( $response );
					} elseif ( ! $skip_data ) {
						$responses[ $action ][] = array(
							'is_error' => false,
							'data'     => $wp_rest_server->response_to_data( $response, '' ),
						);
					}
				}
			} finally {
				if ( $had_flag ) {
					$GLOBALS[ $flag_key ] = $previous_flag;
				} else {
					unset( $GLOBALS[ $flag_key ] );
				}
			}
		}

		return rest_ensure_response( $responses );
	}

	/**
	 * Create a single item in a batch request.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @param array           $item    Request item.
	 * @return \WP_REST_Response|\WP_Error Of WP_Error or WP_REST_Response.
	 */
	protected function create_batch_item( $request, $item ) {
		$new_request = new \WP_REST_Request( 'POST', $request->get_route() );

		// Default parameters.
		$defaults = array();
		$schema   = $this->get_public_item_schema();
		foreach ( $schema['properties'] as $arg => $options ) {
			if ( isset( $options['default'] ) ) {
				$defaults[ $arg ] = $options['default'];
			}
		}

		$new_request->set_default_params( $defaults );

		// Set request parameters.
		$new_request->set_body_params( $item );

		// Set query (GET) parameters.
		$new_request->set_query_params( $request->get_query_params() );

		// Set headers.
		$new_request->set_headers( $request->get_headers() );

		// Create item.
		return $this->create_item( $new_request );
	}

	/**
	 * Update a single item in a batch request.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @param array           $item    Request item.
	 * @return \WP_REST_Response|\WP_Error Of WP_Error or WP_REST_Response.
	 */
	protected function update_batch_item( $request, $item ) {
		$new_request = new \WP_REST_Request( 'PUT', $request->get_route() );

		// Set request parameters.
		$new_request->set_body_params( $item );

		// Set query (GET) parameters.
		$new_request->set_query_params( $request->get_query_params() );

		// Set headers.
		$new_request->set_headers( $request->get_headers() );

		// Update item.
		return $this->update_item( $new_request );
	}

	/**
	 * Delete a single item in a batch request.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @param int              $item    Request item.
	 * @return int Item ID.
	 */
	protected function delete_batch_item( $request, $item ) {
		$new_request = new \WP_REST_Request( 'DELETE', $request->get_route() );

		// Set query (GET) parameters.
		$new_request->set_query_params(
			array(
				'id'    => (int) $item,
				'force' => true,
			)
		);

		// Set headers.
		$new_request->set_headers( $request->get_headers() );

		// Delete item.
		$result = $this->delete_item( $new_request );

		return is_wp_error( $result ) ? $result : (int) $item;
	}

	/**
	 * Imports a single item in a batch request.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @param array           $item    Request item.
	 * @return \WP_REST_Response|\WP_Error Of WP_Error or WP_REST_Response.
	 */
	protected function import_batch_item( $request, $item ) {
		$update     = $request->get_param( 'update' );
		$collection = $this->fetch_collection();

		// Check if we have duplicates.
		foreach ( $collection->keys['unique'] ?? array() as $unique_key ) {

			// Abort if the unique key is not set.
			if ( empty( $item[ $unique_key ] ) ) {
				continue;
			}

			// Fetch matching ID if exists.
			$id = $collection->get_id_by_prop( $unique_key, $item[ $unique_key ] );

			if ( empty( $id ) ) {
				continue;
			}

			// Are updates allowed?
			if ( ! $update ) {
				return array( 'skipped' => true );
			}

			// Imported tokens are additions. Ordinary batch updates can still replace
			// the whole field or use the explicit add and remove operations.
			foreach ( $collection->get_props() as $prop ) {
				$name = $prop->name;
				if ( $prop->readonly || ! $prop->is_tokens || ! $prop->is_meta_key || ! $prop->is_meta_key_multiple || ! isset( $item[ $name ] ) ) {
					continue;
				}

				$add_key = $name . '::add';
				if ( isset( $item[ $add_key ] ) ) {
					// Split string inputs independently so array values retain literal commas.
					$base             = Record::parse_list( $item[ $name ], true );
					$add              = Record::parse_list( $item[ $add_key ], true );
					$item[ $add_key ] = array_merge( $base, $add );
				} else {
					$item[ $add_key ] = $item[ $name ];
				}
				unset( $item[ $name ] );
			}

			// Update item.
			$item['id'] = $id;
			$result     = $this->update_batch_item( $request, $item );
			do_action( $collection->get_full_name() . '_import_item', $item['id'], 'updated' );
			return is_wp_error( $result ) ? $result : array(
				'updated' => true,
				'id'      => $id,
			);
		}

		do_action( $collection->get_full_name() . '_before_import_item', $item );

		// Create item.
		$result = rest_ensure_response( $this->create_batch_item( $request, $item ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$data = $result->get_data();
		$id   = empty( $data['id'] ) ? 0 : $data['id'];
		do_action( $collection->get_full_name() . '_import_item', $id, 'created' );
		return array(
			'created' => true,
			'id'      => $id,
		);
	}

	/**
	 * Get the batch schema, conforming to JSON Schema.
	 *
	 * @return array
	 */
	public function get_public_batch_schema() {
		$schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'batch',
			'type'       => 'object',
			'properties' => array(
				'create' => array(
					'description' => 'List of created resources.',
					'type'        => 'array',
					'context'     => array( 'view', 'edit' ),
					'items'       => array(
						'type' => 'object',
					),
				),
				'update' => array(
					'description' => 'List of updated resources.',
					'type'        => 'array',
					'context'     => array( 'view', 'edit' ),
					'items'       => array(
						'type' => 'object',
					),
				),
				'delete' => array(
					'description' => 'List of deleted resources.',
					'type'        => 'array',
					'context'     => array( 'view', 'edit' ),
					'items'       => array(
						'type' => 'integer',
					),
				),
				'import' => array(
					'description' => 'List of imported resources.',
					'type'        => 'array',
					'context'     => array( 'view', 'edit' ),
					'items'       => array(
						'type' => 'object',
					),
				),
			),
		);

		return $schema;
	}

	/**
	 * Aggregates items.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_Error|\WP_REST_Response Response object on success, or WP_Error object on failure.
	 */
	public function aggregate_items( $request ) {

		$collection = $this->fetch_collection();

		try {
			$query    = $collection->query( $request->get_params() );
			$response = rest_ensure_response( $query->get_aggregate() );

			// Add pagination headers if per_page was set.
			if ( ! empty( $query->query_vars['per_page'] ) ) {
				$response = $this->add_pagination_headers( $query, $response, $request );
			}

			return $response;
		} catch ( Store_Exception $e ) {
			return new \WP_Error( $e->getErrorCode(), $e->getMessage(), $e->getErrorData() );
		}
	}

	/**
	 * Retrieves the collection schema, readable by table components.
	 *
	 * @return \WP_Error|\WP_REST_Response Response object on success, or WP_Error object on failure.
	 */
	public function get_collection_table_schema() {
		$collection = $this->fetch_collection();

		try {
			$schema  = array();
			$default = 'id';
			$hidden  = $collection->hidden;

			foreach ( $collection->get_props() as $prop ) {
				if ( $prop->is_dynamic ) {
					$hidden[] = $prop->name;
				}

				$enum = array();

				if ( is_callable( $prop->enum ) ) {
					$enum = call_user_func( $prop->enum );
				} elseif ( is_array( $prop->enum ) ) {
					$enum = $prop->enum;
				}

				$schema[ $prop->name ] = array(
					'name'         => $prop->name,
					'context'      => $prop->get_rest_schema()['context'] ?? array(),
					'label'        => $prop->label,
					'description'  => $prop->description,
					'length'       => $prop->length,
					'nullable'     => $prop->nullable,
					'default'      => $prop->default,
					'enum'         => $enum,
					'readonly'     => $prop->readonly,
					'multiple'     => $prop->is_meta_key && $prop->is_meta_key_multiple,
					'is_dynamic'   => $prop->is_dynamic,
					'is_boolean'   => $prop->is_boolean(),
					'is_numeric'   => $prop->is_numeric(),
					'is_float'     => $prop->is_float(),
					'is_date'      => $prop->is_date(),
					'is_date_time' => $prop->is_date_time(),
					'is_textarea'  => ! $prop->is_date() && ! $prop->is_tokens && '%s' === $prop->get_data_type() && empty( $prop->length ),
					'is_meta'      => $prop->is_meta_key,
					'is_tokens'    => $prop->is_tokens,
					'js_props'     => $prop->js_props,
				);

				if ( $prop->is_tokens ) {
					$schema[ $prop->name ]['suggestions'] = $prop->get_token_suggestions();
				}
			}

			// If we have an email, set as default.
			if ( isset( $schema['email'] ) ) {
				$default = 'email';
			} elseif ( isset( $schema['name'] ) ) {
				$default = 'name';
			}

			// Make sure the default is first.
			if ( isset( $schema[ $default ] ) ) {
				$schema[ $default ]['is_primary'] = true;
				$default                          = $schema[ $default ];
				unset( $schema[ $default['name'] ] );
				array_unshift( $schema, $default );
			}

			// Remove the callback from the tabs.
			$tabs = array();

			foreach ( $this->get_record_tabs() as $tab_id => $tab ) {
				unset( $tab['callback'] );
				$tabs[ $tab_id ] = $tab;
			}

			return rest_ensure_response(
				apply_filters(
					'hizzle_rest_' . $this->get_normalized_rest_base() . '_collection_js_params',
					array(
						'schema'        => array_values( $schema ),
						'ignore'        => $collection->ignore,
						'hidden'        => $hidden,
						'routes'        => $this->get_admin_app_routes(),
						'labels'        => (object) $collection->labels,
						'settings'      => empty( $collection->settings ) ? null : $collection->settings,
						'id_prop'       => $default,
						'tabs'          => $tabs,
						'fills'         => array(),
						'singular_name' => $collection->get_singular_name(),
						'permissions'   => empty( $collection->capabilities ) ? (object) array() : array(
							'create' => $this->check_record_permissions( 'create' ),
							'edit'   => $this->check_record_permissions( 'bulk_edit' ),
							'delete' => $this->check_record_permissions( 'delete_multiple' ),
						),
					)
				)
			);
		} catch ( Store_Exception $e ) {
			return new \WP_Error( $e->getErrorCode(), $e->getMessage(), $e->getErrorData() );
		}
	}

	/**
	 * Retrieves the collection routes for the admin component.
	 *
	 * @return array
	 */
	public function get_admin_app_routes() {

		$collection = $this->fetch_collection();
		$prefix     = $this->admin_routes_prefix;

		$routes = apply_filters(
			$this->prefix_hook( 'admin_app_routes' ),
			array(
				"$prefix/import" => array(
					'title' => $collection->get_label( 'import', esc_html__( 'Import', 'hizzle-store' ) ),
				),
			)
		);

		if ( ! empty( $collection->capabilities ) && ! $this->check_record_permissions( 'create' ) ) {
			unset( $routes[ "$prefix/import" ] );
		}

		// Add leading / to all routes.
		$new_routes = array();

		foreach ( $routes as $route => $data ) {
			$new_routes[ '/' . ltrim( $route, '/' ) ] = $data;
		}

		return $new_routes;
	}

	/**
	 * Retrieves the collection overview tabs.
	 *
	 * @return array
	 */
	public function get_record_tabs() {
		return apply_filters( $this->prefix_hook( 'record_tabs' ), array() );
	}

	/**
	 * Get normalized rest base.
	 *
	 * @return string
	 */
	protected function get_normalized_rest_base() {
		return preg_replace( '/\(.*\)\//i', '', substr( $this->namespace, 0, -3 ) . '_' . $this->rest_base );
	}

	/**
	 * Prefixes a hook with the normalized rest base.
	 *
	 * @return string
	 */
	protected function prefix_hook( $hook ) {
		return 'hizzle_rest_' . $this->get_normalized_rest_base() . '_' . $hook;
	}
}
