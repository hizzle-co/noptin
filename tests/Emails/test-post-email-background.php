<?php
/** Regression coverage for post email creation, background generation, and delivery. */

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

use Hizzle\Noptin\Emails\Email;
use Hizzle\Noptin\Emails\Bulk\Main as Bulk;
use Hizzle\Noptin\Tasks\Main as Tasks;

/** Exercise real REST handlers, scheduled tasks, generators, and the bulk queue. */
class Test_Post_Email_Background extends Noptin_Regression_Test_Case {

	/** @var array Real plugin metadata definitions captured before WordPress clears them. */
	private static $campaign_meta_schema;

	/** Preserve the real schema during test discovery, before any test teardown unregisters it. */
	public static function capture_campaign_schema() {
		self::$campaign_meta_schema = get_registered_meta_keys( 'post', 'noptin-campaign' );
	}

	/** @var int Administrator who owns the source automation. */
	private $admin;

	/** @var bool Whether the fixture site has an active license. */
	private $licensed = true;

	/** @var array Original per-request trigger/action rule caches. */
	private $rule_caches = array();

	/** @var WP_REST_Server|null Original REST server shared by the surrounding suite. */
	private $original_rest_server;

	/** @var mixed Original trigger-specific email merge tags. */
	private $original_smart_tags;

	/** @var array Original request globals modified by notification/digest generation. */
	private $request_globals;

	/** @var array Task hashes from the surrounding simulated request. */
	private $scheduled_task_hashes;

	/** Prepare an isolated transport and hold delivery until queue assertions finish. */
	public function set_up() {
		parent::set_up();
		// Use DELETE rather than delete_all(), whose TRUNCATE commits the WordPress
		// test transaction and leaks campaign fixtures into later cases. The request-local
		// duplicate cache must not retain jobs or reused post IDs from earlier cases.
		global $wpdb;
		// Programmatic/REST campaign fixtures are not owned by the post factory.
		// Remove their queue entries explicitly before exercising the next campaign.
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'noptin-campaign'" );
		foreach ( array( 'tasks', 'automation_rules', 'subscribers', 'email_logs' ) as $name ) {
			$table = noptin()->db()->store->get( $name )->get_db_table_name();
			$wpdb->query( "DELETE FROM $table" );
		}
		$hashes = new ReflectionProperty( Tasks::class, 'scheduled_tasks' );
		$hashes->setAccessible( true );
		$this->scheduled_task_hashes = $hashes->getValue();
		$hashes->setValue( null, array() );

		$this->original_smart_tags = noptin()->emails->tags->smart_tags;
		$this->request_globals = array();
		foreach ( array( 'noptin_current_trigger_args', 'noptin_email_force_skip', 'noptin_email_meta_data', 'noptin_current_title_tag', 'noptin_current_task_user', 'current_noptin_task' ) as $key ) {
			$this->request_globals[ $key ] = array( array_key_exists( $key, $GLOBALS ), $GLOBALS[ $key ] ?? null );
		}
		// WordPress's test teardown unregisters all metadata. Re-register the real
		// plugin schema before each REST request, as init does in a fresh request.
		foreach ( self::$campaign_meta_schema as $key => $schema ) {
			register_post_meta( 'noptin-campaign', $key, $schema );
		}
		// REST registers metadata filters lazily. Rebuild its request state for each
		// case, rather than retaining a server whose hooks the previous case restored.
		$this->original_rest_server = $GLOBALS['wp_rest_server'] ?? null;
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
		$rules = new ReflectionProperty( Hizzle\Noptin\Automation_Rules\Trigger_Action::class, 'rules' );
		$rules->setAccessible( true );
		$this->rule_caches = array();
		foreach ( array_merge( noptin()->automation_rules->get_triggers(), noptin()->automation_rules->get_actions() ) as $handler ) {
			$this->rule_caches[] = array( $handler, $rules->getValue( $handler ) );
			$rules->setValue( $handler, null );
		}

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->licensed = true;
		update_option( 'noptin_options', array() );
		update_option( 'timezone_string', 'UTC' );
		update_option( 'gmt_offset', 0 );
		add_filter( 'get_noptin_option_allow_editors', '__return_false' );
		add_filter( 'pre_option_noptin_helper_data', function () {
			return $this->licensed ? array( 'license_key' => 'post-email-background-fixture' ) : array();
		}, PHP_INT_MAX );
		add_filter( 'pre_transient_noptin_license_post-email-background-fixture', static function () {
			return (object) array( 'is_active' => true, 'is_active_on_site' => true, 'has_expired' => false );
		} );
		add_filter( 'noptin_saved_task_background_run', '__return_true', PHP_INT_MAX );
		remove_action( 'shutdown', array( $GLOBALS['noptin_tasks'], 'run_overdue_tasks_on_shutdown' ), 1 );
		Bulk::clear_scheduled_tasks();
		Bulk::release_lock();
		// Clear simulated foreign leases as fixture state, not as a sender release.
		delete_option( Bulk::LOCK_KEY );
		$this->assertTrue( Bulk::acquire_lock() );
		Noptin_Test_Email_Sender::reset();
		Noptin_Test_Email_Sender::register();
	}

	/** Release per-test locks and restore the parent test's hooks and user. */
	public function tear_down() {
		$rules = new ReflectionProperty( Hizzle\Noptin\Automation_Rules\Trigger_Action::class, 'rules' );
		$rules->setAccessible( true );
		foreach ( $this->rule_caches as list( $handler, $cache ) ) {
			$rules->setValue( $handler, $cache );
		}
		Bulk::release_lock();
		delete_option( Bulk::LOCK_KEY );
		Bulk::clear_scheduled_tasks();
		Noptin_Test_Email_Sender::unregister();
		Noptin_Test_Email_Sender::reset();
		$GLOBALS['wp_rest_server'] = $this->original_rest_server;
		noptin()->emails->tags->smart_tags = $this->original_smart_tags;
		foreach ( $this->request_globals as $key => list( $exists, $value ) ) {
			if ( $exists ) {
				$GLOBALS[ $key ] = $value;
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		$hashes = new ReflectionProperty( Tasks::class, 'scheduled_tasks' );
		$hashes->setAccessible( true );
		$hashes->setValue( null, $this->scheduled_task_hashes );
		parent::tear_down();
	}

	/**
	 * Make a real campaign REST request, including edit context for response metadata.
	 *
	 * @param array $params Request body.
	 * @param int   $id Existing campaign ID, or zero for creation.
	 * @return WP_REST_Response
	 */
	private function rest_campaign( $params, $id = 0 ) {
		$request = new WP_REST_Request( 'POST', '/wp/v2/noptin-campaign' . ( $id ? '/' . $id : '' ) );
		$request->set_param( 'context', 'edit' );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	/**
	 * Save and publish a source email through PHP or the actual REST controller.
	 *
	 * @param string $subtype Automation subtype.
	 * @param string $format Composition format.
	 * @param string $method PHP or REST creation path.
	 * @param array  $options Overrides for timing, recipients, and content.
	 * @return Email
	 */
	private function source( $subtype, $format = 'normal', $method = 'php', $options = array() ) {
		$is_digest = 0 === strpos( $subtype, 'latest_' );
		$tag = false !== strpos( $subtype, 'page_published' ) ? 'page' : 'post';
		$content = $is_digest
			? '[[posts post_type="post" skiponempty=yes since_last_send=yes style=list]]'
			: '<h2>[[' . $tag . '.title]]</h2>[[' . $tag . '.content]]';
		$options = array_merge( array(
			'automation_type' => $subtype,
			'email_sender' => 'noptin',
			'email_type' => $format,
			'template' => 'paste',
			'content_' . $format => $content,
			'frequency' => 'daily',
			'time' => '10:01',
			'day' => '1',
			'date' => '15',
			'year_day' => 100,
			'x_days' => 2,
			'next_send' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			'from_email' => 'newsletter@example.test',
			'from_name' => 'Post email fixture',
			'subject' => $is_digest ? 'Latest posts fixture' : 'New article: [[' . $tag . '.title]]',
		), $options );
		$content = 'visual' === $format ? '<!-- wp:paragraph --><p>' . $options[ 'content_' . $format ] . '</p><!-- /wp:paragraph -->' : '';
		if ( 'rest' === $method ) {
			$response = $this->rest_campaign( array(
				'title' => 'Post email background fixture',
				'status' => 'draft',
				'content' => $content,
				'meta' => array( 'campaign_type' => 'automation', 'automation_type' => $subtype, 'campaign_data' => $options ),
			) );
			$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$id = $response->get_data()['id'];
			$response = $this->rest_campaign( array( 'status' => 'publish' ), $id );
			$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$source = new Email( $id );
		} else {
			$source = new Email( array(
				'author' => $this->admin, 'type' => 'automation', 'status' => 'publish',
				'name' => 'Post email background fixture', 'subject' => $options['subject'],
				'content' => $content, 'options' => $options,
			) );
			$this->assertTrue( $source->save() );
		}
		$this->assertSame( 'publish', $source->status );
		$this->assertTrue( $source->can_send(), wp_json_encode( array( 'error' => $source->can_send( true ), 'options' => $source->options ) ) );
		$this->assertSame( $format, $source->get_email_type() );
		return $source;
	}

	/**
	 * Fetch generated newsletters without hiding a mistakenly saved draft.
	 *
	 * @param Email $source Source automation.
	 * @return WP_Post[]
	 */
	private function newsletters( $source ) {
		return get_posts( array( 'post_type' => 'noptin-campaign', 'post_status' => 'any', 'post_parent' => $source->id, 'numberposts' => -1 ) );
	}

	/**
	 * Assert both independent delivery watchdogs are scheduled exactly once.
	 *
	 * @param int $expected Expected pending task count per hook.
	 */
	private function assert_queue( $expected = 1 ) {
		foreach ( array( Bulk::TASK_HOOK, Bulk::HEALTH_CHECK_HOOK ) as $hook ) {
			$this->assertSame( $expected, (int) Tasks::query( array( 'hook' => $hook, 'status' => 'pending' ), 'count' ), $hook );
		}
	}

	/**
	 * Run only a source's pending jobs through the real task claim/process path.
	 *
	 * @param string $hook Task hook.
	 * @param array  $query Additional task selection.
	 * @return int Number of processed tasks.
	 */
	private function process_tasks( $hook, $query = array() ) {
		$count = 0;
		foreach ( Tasks::query( array_merge( array( 'hook' => $hook, 'status' => 'pending', 'per_page' => 100 ), $query ) ) as $task ) {
			$task->process();
			$this->assertSame( 'complete', Tasks::get( $task->get_id() )->get_status(), wp_json_encode( $task->get_logs() ) );
			++$count;
		}
		return $count;
	}

	/**
	 * Run a recurring source's already-scheduled job, without opening the email screen.
	 *
	 * @param Email  $source Source campaign.
	 * @param string $hook Scheduled callback hook.
	 */
	private function run_recurring( $source, $hook = 'noptin_send_latest_posts_digest' ) {
		$tasks = array_filter( Tasks::query( array( 'hook' => $hook, 'status' => 'pending', 'per_page' => 100 ) ), static function ( $task ) use ( $source ) {
			return array( $source->id ) === json_decode( $task->get_args(), true );
		} );
		$this->assertCount( 1, $tasks, 'The saved source must schedule exactly one occurrence.' );
		foreach ( $tasks as $task ) {
			$task->process();
			$this->assertSame( 'complete', Tasks::get( $task->get_id() )->get_status(), wp_json_encode( $task->get_logs() ) );
		}
	}

	/**
	 * Cover the complete format, creation-path, and supported digest frequency matrix.
	 *
	 * @return array Named cases.
	 */
	public static function digest_cases() {
		$cases = array();
		foreach ( array( 'php', 'rest' ) as $method ) {
			foreach ( array( 'normal', 'plain_text', 'visual' ) as $format ) {
				foreach ( array( 'daily', 'weekly', 'monthly', 'yearly', 'x_days' ) as $frequency ) {
					$cases[ "$method-$format-$frequency" ] = array( $method, $format, $frequency );
				}
			}
		}
		return $cases;
	}

	/**
	 * A real scheduled digest must render posts and queue delivery while logged out.
	 *
	 * @dataProvider digest_cases
	 * @param string $method Source creation API.
	 * @param string $format Composition format.
	 * @param string $frequency Schedule frequency.
	 */
	public function test_post_digest_queues_and_sends_in_background( $method, $format, $frequency ) {
		$post = self::factory()->post->create( array( 'post_title' => 'Eligible digest article', 'post_content' => 'Digest article body', 'post_status' => 'publish' ) );
		$source = $this->source( 'latest_posts_digest', $format, $method, array( 'frequency' => $frequency ) );
		wp_set_current_user( 0 );
		$this->run_recurring( $source );
		$this->assertSame( 0, get_current_user_id(), 'Background generation must not impersonate the author.' );
		$children = $this->newsletters( $source );
		$this->assertCount( 1, $children );
		$newsletter = new Email( $children[0]->ID );
		$this->assertSame( 'publish', $newsletter->status );
		$this->assertSame( $this->admin, (int) $newsletter->author );
		$this->assertSame( $format, $newsletter->get_email_type() );
		$this->assertTrue( $newsletter->can_send() );
		$this->assertStringContainsString( 'Eligible digest article', $newsletter->get_content( $format ) );
		$this->assertStringNotContainsString( '[[posts', $newsletter->get_content( $format ) );
		$this->assert_queue();
		$this->assertGreaterThan( time(), next_scheduled_noptin_background_action( 'noptin_send_latest_posts_digest', $source->id ) );
		// Repeated invocation on the same day must not create a second newsletter.
		do_action( 'noptin_send_latest_posts_digest', $source->id );
		$this->assertCount( 1, $this->newsletters( $source ) );
		$this->assert_queue();
		$this->deliver_queued_newsletter( $newsletter );
	}

	/**
	 * Cover notifications from both campaign APIs, every format, and post/page triggers.
	 *
	 * @return array Named cases.
	 */
	public static function notification_cases() {
		$cases = array();
		foreach ( array( 'php', 'rest' ) as $method ) {
			foreach ( array( 'normal', 'plain_text', 'visual' ) as $format ) {
				foreach ( array( 'post', 'page' ) as $post_type ) {
					foreach ( array( 'direct', 'rest', 'scheduled', 'draft' ) as $publication ) {
						foreach ( array( 'cron', 'publisher' ) as $actor ) {
							$cases[ "$method-$format-$post_type-$publication-$actor" ] = array( $method, $format, $post_type, $publication, $actor );
						}
					}
				}
			}
		}
		return $cases;
	}

	/**
	 * Publish a post, run its real background jobs, and deliver the generated email.
	 *
	 * @dataProvider notification_cases
	 * @param string $method Source creation API.
	 * @param string $format Composition format.
	 * @param string $post_type Published object type.
	 * @param string $publication Post publication path.
	 * @param string $actor Task runner's authentication context.
	 */
	public function test_new_post_notification_queues_and_sends_in_background( $method, $format, $post_type, $publication, $actor ) {
		$source = $this->source( 'automation_rule_' . $post_type . '_published', $format, $method );
		$rule_id = (int) $source->get( 'automation_rule' );
		$this->assertGreaterThan( 0, $rule_id );
		// The publishing author need not have Noptin permissions; the saved automation owns delivery.
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$args = array( 'post_type' => $post_type, 'post_author' => $author, 'post_title' => 'New notification article', 'post_content' => 'Notification article body', 'post_status' => 'publish' );
		if ( 'rest' === $publication ) {
			$request = new WP_REST_Request( 'POST', '/wp/v2/' . ( 'post' === $post_type ? 'posts' : 'pages' ) );
			$request->set_body_params( array( 'title' => $args['post_title'], 'content' => $args['post_content'], 'status' => 'publish', 'author' => $author ) );
			$response = rest_do_request( $request );
			$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$post_id = $response->get_data()['id'];
		} else {
			if ( 'scheduled' === $publication ) {
				$args['post_status'] = 'future';
				$args['post_date'] = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
			} elseif ( 'draft' === $publication ) {
				$args['post_status'] = 'draft';
			}
			$post_id = self::factory()->post->create( $args );
			if ( 'direct' !== $publication ) {
				$this->assertCount( 0, $this->newsletters( $source ) );
				wp_set_current_user( 0 );
				wp_publish_post( $post_id );
			}
		}
		wp_set_current_user( 'cron' === $actor ? 0 : $author );
		$this->assertSame( 1, $this->process_tasks( 'noptin_force_trigger_new_post_notification', array( 'args' => wp_json_encode( array( $post_id ) ) ) ) );
		$this->process_tasks( 'noptin_run_automation_rule', array( 'primary_id' => $rule_id ) );
		$children = $this->newsletters( $source );
		$this->assertCount( 1, $children );
		$newsletter = new Email( $children[0]->ID );
		$this->assertSame( 'publish', $newsletter->status );
		$this->assertSame( $this->admin, (int) $newsletter->author );
		$this->assertSame( 'New article: New notification article', $newsletter->get_subject() );
		$this->assertStringContainsString( 'Notification article body', $newsletter->get_content( $format ) );
		$this->assertStringNotContainsString( '[[post.', $newsletter->get_content( $format ) );
		$this->assertSame( $post_id, (int) $newsletter->get( 'source_post_id' ) );
		$this->assert_queue();
		$this->assertSame( 'cron' === $actor ? 0 : $author, get_current_user_id() );
		// A later edit is not a new publication and must not enqueue another notification.
		wp_update_post( array( 'ID' => $post_id, 'post_content' => 'Edited notification article body' ) );
		$this->assertSame( 0, $this->process_tasks( 'noptin_force_trigger_new_post_notification' ) );
		$this->assertCount( 1, $this->newsletters( $source ) );
		wp_set_current_user( 0 );
		$this->deliver_queued_newsletter( $newsletter );
	}

	/**
	 * Cover absent/new posts, publication visibility, skip controls, and source state.
	 *
	 * @return array Named cases.
	 */
	public static function digest_edge_cases() {
		$cases = array();
		foreach ( array( 'normal', 'plain_text', 'visual' ) as $format ) {
			foreach ( array( 'empty', 'empty-allowed', 'unpublished', 'password', 'no-new-posts', 'new-posts', 'skip-day', 'paused', 'draft', 'deleted', 'manual' ) as $scenario ) {
				$cases[ "$format-$scenario" ] = array( $format, $scenario );
			}
		}
		return $cases;
	}

	/**
	 * Intentionally skipped digests must leave no newsletter or sending task behind.
	 *
	 * @dataProvider digest_edge_cases
	 * @param string $format Composition format.
	 * @param string $scenario Post inventory or scheduling edge case.
	 */
	public function test_digest_selection_and_skip_controls( $format, $scenario ) {
		$options = array( 'content_' . $format => 'Digest introduction. [[posts post_type="post" skiponempty=yes since_last_send=yes style=list]]' );
		if ( 'empty-allowed' === $scenario ) {
			$options['skip_if_all_items_empty'] = false;
			$options[ 'content_' . $format ] = 'Digest introduction. [[posts post_type="post" skiponempty=no since_last_send=yes style=list]]';
		}
		if ( 'skip-day' === $scenario ) {
			$options['skip_days'] = array( (int) gmdate( 'w' ) );
		}
		if ( 'manual' === $scenario ) {
			$options['frequency'] = 'manual';
		}
		if ( 'unpublished' === $scenario ) {
			foreach ( array( 'draft', 'private', 'pending', 'future', 'trash' ) as $status ) {
				self::factory()->post->create( array( 'post_title' => 'Excluded ' . $status, 'post_status' => $status, 'post_date' => gmdate( 'Y-m-d H:i:s', time() + ( 'future' === $status ? HOUR_IN_SECONDS : -HOUR_IN_SECONDS ) ) ) );
			}
		} elseif ( 'password' === $scenario ) {
			self::factory()->post->create( array( 'post_title' => 'Excluded protected article', 'post_status' => 'publish', 'post_password' => 'fixture-password' ) );
		} elseif ( ! in_array( $scenario, array( 'empty', 'empty-allowed' ), true ) ) {
			self::factory()->post->create( array( 'post_title' => 'Eligible new digest article', 'post_status' => 'publish' ) );
		}
		$source = $this->source( 'latest_posts_digest', $format, 'rest', $options );
		if ( in_array( $scenario, array( 'no-new-posts', 'new-posts' ), true ) ) {
			update_post_meta( $source->id, '_noptin_last_send', time() - DAY_IN_SECONDS );
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_date' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ), 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ), array( 'post_title' => 'Eligible new digest article' ) );
			if ( 'new-posts' === $scenario ) {
				self::factory()->post->create( array( 'post_title' => 'Fresh digest article', 'post_status' => 'publish' ) );
			}
		}
		if ( 'paused' === $scenario ) {
			update_post_meta( $source->id, 'paused', 1 );
		} elseif ( 'draft' === $scenario ) {
			$response = $this->rest_campaign( array( 'status' => 'draft' ), $source->id );
			$this->assertSame( 200, $response->get_status() );
		} elseif ( 'deleted' === $scenario ) {
			wp_delete_post( $source->id, true );
		}
		wp_set_current_user( 0 );
		if ( in_array( $scenario, array( 'draft', 'deleted', 'manual' ), true ) ) {
			$this->assertFalse( next_scheduled_noptin_background_action( 'noptin_send_latest_posts_digest', $source->id ) );
			if ( 'manual' === $scenario ) {
				do_action( 'noptin_send_latest_posts_digest', $source->id );
			}
		} else {
			$this->run_recurring( $source );
		}
		$should_send = in_array( $scenario, array( 'empty-allowed', 'new-posts', 'manual' ), true );
		$children = $this->newsletters( $source );
		$this->assertCount( $should_send ? 1 : 0, $children );
		$this->assert_queue( $should_send ? 1 : 0 );
		if ( $should_send ) {
			$newsletter = new Email( $children[0]->ID );
			$this->assertTrue( $newsletter->can_send() );
			if ( 'new-posts' === $scenario ) {
				$this->assertStringContainsString( 'Fresh digest article', $newsletter->get_content( $format ) );
				$this->assertStringNotContainsString( 'Eligible new digest article', $newsletter->get_content( $format ) );
			}
		}
	}

	/** A second day's digest must create another newsletter without duplicate watchdogs. */
	public function test_digest_repeats_after_last_send_day() {
		self::factory()->post->create( array( 'post_title' => 'First digest article', 'post_status' => 'publish' ) );
		$source = $this->source( 'latest_posts_digest' );
		wp_set_current_user( 0 );
		$this->run_recurring( $source );
		$this->assertCount( 1, $this->newsletters( $source ) );
		$this->assert_queue();
		update_post_meta( $source->id, '_noptin_last_send', time() - DAY_IN_SECONDS );
		self::factory()->post->create( array( 'post_title' => 'Next digest article', 'post_status' => 'publish' ) );
		$this->run_recurring( $source );
		$this->assertCount( 2, $this->newsletters( $source ) );
		$this->assert_queue();
	}

	/** A sending limit must retain a watchdog and resume without an administrator visit. */
	public function test_digest_sending_limit_resumes_in_background() {
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$source = $this->source( 'latest_posts_digest' );
		$limited = true;
		add_filter( 'noptin_max_emails_per_period', static function () { return 100; } );
		add_filter( 'noptin_email_sending_limit_reached', static function () use ( &$limited ) { return $limited; }, PHP_INT_MAX );
		wp_set_current_user( 0 );
		$this->run_recurring( $source );
		$this->assertCount( 1, $this->newsletters( $source ) );
		$this->assertSame( 0, (int) Tasks::query( array( 'hook' => Bulk::TASK_HOOK, 'status' => 'pending' ), 'count' ) );
		$this->assertSame( 1, (int) Tasks::query( array( 'hook' => Bulk::HEALTH_CHECK_HOOK, 'status' => 'pending' ), 'count' ) );
		$limited = false;
		$this->assertSame( 1, $this->process_tasks( Bulk::HEALTH_CHECK_HOOK ) );
		$this->assert_queue();
	}

	/** Browser recovery must still restore missing delivery tasks for an allowed administrator. */
	public function test_browser_recovery_preserves_digest_queue() {
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$source = $this->source( 'latest_posts_digest' );
		wp_set_current_user( 0 );
		$this->run_recurring( $source );
		$this->assert_queue();
		Bulk::clear_scheduled_tasks();
		wp_set_current_user( $this->admin );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/noptin-campaign/browser' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assert_queue();
	}

	/**
	 * Cover author access on every kind of background publication, including general access.
	 *
	 * @return array Named cases.
	 */
	public static function background_permission_cases() {
		$cases = array();
		foreach ( array( 'newsletter', 'automation' ) as $type ) {
			foreach ( array( 'admin', 'type-only', 'general-only', 'denied', 'revoked', 'missing' ) as $access ) {
				foreach ( array( 'publish', 'future', 'draft-to-publish', 'future-to-publish', 'published-update' ) as $transition ) {
					$cases[ "$type-$access-$transition" ] = array( $type, $access, $transition );
				}
			}
		}
		return $cases;
	}

	/**
	 * Programmatic callers own authorization regardless of the author's capabilities.
	 *
	 * @dataProvider background_permission_cases
	 * @param string $type Stored campaign type.
	 * @param string $access Author access profile.
	 * @param string $transition Save transition.
	 */
	public function test_programmatic_publication_is_independent_of_author_access( $type, $access, $transition ) {
		$author = 'admin' === $access ? $this->admin : ( 'missing' === $access ? 0 : self::factory()->user->create( array( 'role' => 'author' ) ) );
		if ( in_array( $access, array( 'type-only', 'revoked', 'general-only' ), true ) ) {
			$user = get_userdata( $author );
			$cap = 'general-only' === $access ? 'manage_noptin_campaigns' : get_noptin_campaign_type_capability( $type );
			$user->add_cap( $cap );
			if ( 'revoked' === $access ) {
				$user->remove_cap( $cap );
			}
		}
		remove_all_actions( 'noptin_' . $type . '_campaign_saved' );
		remove_all_actions( 'noptin_' . $type . '_campaign_published' );
		$saved = array();
		$published = array();
		add_action( 'noptin_' . $type . '_campaign_saved', static function ( $email ) use ( &$saved ) { $saved[] = $email->id; } );
		add_action( 'noptin_' . $type . '_campaign_published', static function ( $email ) use ( &$published ) { $published[] = $email->id; } );
		$args = array(
			'post_type' => 'noptin-campaign', 'post_status' => 'future' === $transition ? 'future' : 'publish',
			'post_author' => $author, 'post_title' => 'Background authorization fixture',
			'post_content' => '<!-- wp:paragraph --><p>Background content</p><!-- /wp:paragraph -->',
			'meta_input' => array( 'campaign_type' => $type, 'campaign_data' => (object) array( 'subject' => 'Background fixture', 'email_sender' => 'noptin', 'custom_css' => '' ) ),
		);
		if ( in_array( $transition, array( 'future', 'future-to-publish' ), true ) ) {
			$args['post_date'] = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
		}
		if ( in_array( $transition, array( 'draft-to-publish', 'future-to-publish', 'published-update' ), true ) ) {
			$args['post_status'] = 'draft-to-publish' === $transition ? 'draft' : ( 'future-to-publish' === $transition ? 'future' : 'publish' );
			$id = wp_insert_post( $args, true );
			$saved = array();
			$published = array();
			wp_set_current_user( 0 );
			if ( 'published-update' === $transition ) {
				wp_update_post( array( 'ID' => $id, 'post_title' => 'Background title update' ) );
			} else {
				wp_publish_post( $id );
			}
		} else {
			wp_set_current_user( 0 );
			$id = wp_insert_post( $args, true );
		}
		$this->assertNotWPError( $id );
		$this->assertSame( array( $id ), $saved );
		$this->assertSame( ! in_array( $transition, array( 'future', 'published-update' ), true ) ? array( $id ) : array(), $published );
		$this->assertSame( 0, get_current_user_id() );
	}

	/** PHP callers own authorization; the same user's REST write must still be rejected. */
	public function test_programmatic_publication_does_not_bypass_rest_permissions() {
		$caller = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $caller );
		$id = wp_insert_post( array(
			'post_type' => 'noptin-campaign', 'post_status' => 'publish', 'post_author' => $this->admin,
			'post_title' => 'Programmatic campaign',
			'post_content' => '<!-- wp:paragraph --><p>Programmatic content</p><!-- /wp:paragraph -->',
			'meta_input' => array( 'campaign_type' => 'newsletter', 'campaign_data' => (object) array( 'subject' => 'Programmatic fixture', 'email_sender' => 'noptin', 'content_normal' => 'Programmatic body', 'custom_css' => '' ) ),
		) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assert_queue();
		$request = $this->rest_campaign( array( 'title' => 'Forbidden REST update', 'status' => 'draft' ), $id );
		$this->assertSame( 403, $request->get_status() );
		$this->assertSame( 'Programmatic campaign', get_the_title( $id ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assert_queue();
	}

	/**
	 * Cover REST creation and both immediate and scheduled publication for every format.
	 *
	 * @return array Named cases.
	 */
	public static function rest_publication_cases() {
		$cases = array();
		foreach ( array( 'normal', 'plain_text', 'visual' ) as $format ) {
			foreach ( array( 'publish', 'draft', 'future' ) as $status ) {
				$cases[ "$format-$status" ] = array( $format, $status );
			}
		}
		return $cases;
	}

	/**
	 * Authorized REST writes must reach the same sending queue as programmatic writes.
	 *
	 * @dataProvider rest_publication_cases
	 * @param string $format Composition format.
	 * @param string $status Initial REST campaign status.
	 */
	public function test_rest_newsletter_creation_and_publication( $format, $status ) {
		$params = array(
			'title' => 'REST newsletter', 'status' => $status,
			'content' => '<!-- wp:paragraph --><p>REST newsletter body</p><!-- /wp:paragraph -->',
			'meta' => array( 'campaign_type' => 'newsletter', 'campaign_data' => array(
				'subject' => 'REST newsletter subject', 'email_type' => $format,
				'email_sender' => 'noptin', 'content_' . $format => 'REST newsletter body', 'custom_css' => '',
			) ),
		);
		if ( 'future' === $status ) {
			$params['date'] = gmdate( 'Y-m-d\TH:i:s', time() + HOUR_IN_SECONDS );
		}
		$response = $this->rest_campaign( $params );
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$id = $response->get_data()['id'];
		$this->assertSame( $status, get_post_status( $id ) );
		if ( 'publish' !== $status ) {
			$this->assert_queue( 0 );
			if ( 'future' === $status ) {
				wp_set_current_user( 0 );
				wp_publish_post( $id );
			} else {
				$response = $this->rest_campaign( array( 'status' => 'publish' ), $id );
				$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
			}
		}
		$this->assertSame( 'publish', get_post_status( $id ) );
		$newsletter = new Email( $id );
		$this->assertTrue( $newsletter->can_send() );
		$this->assertSame( $format, $newsletter->get_email_type() );
		$this->assert_queue();
		wp_set_current_user( 0 );
		$this->deliver_queued_newsletter( $newsletter );
	}

	/** Legacy/default-valued newsletters must be discoverable by both queue selectors. */
	public function test_missing_default_campaign_type_stays_in_the_sending_queue() {
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$source = $this->source( 'latest_posts_digest' );
		wp_set_current_user( 0 );
		$this->run_recurring( $source );
		$children = $this->newsletters( $source );
		$this->assertCount( 1, $children );
		$id = $children[0]->ID;
		// WordPress 6.4 REST can omit default-valued metadata; simulate it on every
		// supported version so this regression cannot disappear behind a Core fix.
		delete_post_meta( $id, 'campaign_type' );
		Bulk::clear_scheduled_tasks();
		$this->assertFalse( metadata_exists( 'post', $id, 'campaign_type' ) );
		$this->assertSame( 'newsletter', ( new Email( $id ) )->type );
		$this->assertSame( $id, Bulk::prepare_pending_campaign()->id );
		$this->assertSame( $id, Bulk::has_pending_campaign()->id );
		Bulk::send_pending();
		$this->assert_queue();
		$this->deliver_queued_newsletter( new Email( $id ) );
	}

	/** Anonymous REST writes must fail before inserting any campaign or queuing delivery. */
	public function test_anonymous_rest_creation_has_no_side_effects() {
		$before = get_posts( array( 'post_type' => 'noptin-campaign', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) );
		wp_set_current_user( 0 );
		foreach ( array( 'newsletter', 'automation' ) as $type ) {
			foreach ( array( 'draft', 'publish', 'future' ) as $status ) {
				$response = $this->rest_campaign( array(
					'title' => 'Forbidden REST campaign', 'status' => $status,
					'date' => gmdate( 'Y-m-d\TH:i:s', time() + HOUR_IN_SECONDS ),
					'meta' => array( 'campaign_type' => $type, 'automation_type' => 'latest_posts_digest' ),
				) );
				$this->assertContains( $response->get_status(), array( 401, 403 ) );
			}
		}
		$this->assertSame( $before, get_posts( array( 'post_type' => 'noptin-campaign', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) );
		$this->assert_queue( 0 );
	}

	/** Free post notifications must keep working after a saved source's license expires. */
	public function test_post_notification_delivery_after_license_expiry() {
		$source = $this->source( 'automation_rule_post_published' );
		$this->licensed = false;
		$this->assertFalse( noptin_has_alk() );
		self::factory()->post->create( array( 'post_status' => 'publish', 'post_author' => $this->admin, 'post_title' => 'Unlicensed notification article' ) );
		wp_set_current_user( 0 );
		$this->assertSame( 1, $this->process_tasks( 'noptin_force_trigger_new_post_notification' ) );
		$this->process_tasks( 'noptin_run_automation_rule', array( 'primary_id' => (int) $source->get( 'automation_rule' ) ) );
		$children = $this->newsletters( $source );
		$this->assertCount( 1, $children );
		$this->assert_queue();
		$this->deliver_queued_newsletter( new Email( $children[0]->ID ) );
	}

	/** An empty recipient list must finish the queue without errors or external mail. */
	public function test_digest_with_no_subscribers_completes_cleanly() {
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$source = $this->source( 'latest_posts_digest' );
		wp_set_current_user( 0 );
		$this->run_recurring( $source );
		$this->assert_queue();
		$children = $this->newsletters( $source );
		$this->assertCount( 1, $children );
		Bulk::release_lock();
		add_filter( 'noptin_bulk_email_dispatch_next', '__return_false', PHP_INT_MAX );
		$this->assertSame( 1, $this->process_tasks( Bulk::TASK_HOOK ) );
		$this->assertCount( 0, $this->newsletters( $source ), 'Generated newsletters with no recipients are cleaned up after processing.' );
		$this->assertFalse( Bulk::prepare_pending_campaign() );
		$this->assertEmpty( Noptin_Test_Email_Sender::$recipients );
		$this->assertSame( '', get_post_meta( $children[0]->ID, '_bulk_email_last_error', true ) );
	}

	/** @return array Composition formats and the two background email families. */
	public static function literal_notification_cases() {
		$cases = array();
		foreach ( array( 'normal', 'plain_text', 'visual' ) as $format ) {
			foreach ( array( 'notification', 'digest' ) as $family ) {
				$cases[ "$format-$family" ] = array( $format, $family );
			}
		}
		return $cases;
	}

	/**
	 * An author cannot create coupons through the saved notification or digest.
	 * @dataProvider literal_notification_cases
	 * @param string $format Email format.
	 * @param string $family Notification or digest.
	 */
	public function test_author_content_cannot_execute_coupon_tags( $format, $family ) {
		$executions = 0;
		noptin()->emails->tags->add_tag( 'noptin_coupon_code', array( 'callback' => static function () use ( &$executions ) {
			++$executions;
			return 'MINTED-COUPON';
		} ) );
		$source = $this->source( 'notification' === $family ? 'automation_rule_post_published' : 'latest_posts_digest', $format );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$payload = '[[noptin_coupon_code value=100]]';
		$post_id = self::factory()->post->create( array(
			'post_author' => $author, 'post_status' => 'publish',
			'post_title' => 'Author title ' . $payload,
			'post_excerpt' => 'Author excerpt ' . $payload,
			'post_content' => '<p>Author content ' . $payload . '</p>',
		) );
		wp_set_current_user( 0 );
		if ( 'notification' === $family ) {
			$this->assertSame( 1, $this->process_tasks( 'noptin_force_trigger_new_post_notification', array( 'args' => wp_json_encode( array( $post_id ) ) ) ) );
			$this->process_tasks( 'noptin_run_automation_rule', array( 'primary_id' => (int) $source->get( 'automation_rule' ) ) );
		} else {
			$this->run_recurring( $source );
		}
		$children = $this->newsletters( $source );
		$this->assertCount( 1, $children );
		$newsletter = new Email( $children[0]->ID );
		$this->assertSame( 0, $executions, 'Generating the saved newsletter must not mint coupons.' );
		$this->deliver_queued_newsletter( $newsletter );
		$this->assertSame( 0, $executions, 'Per-recipient delivery must not mint coupons.' );
		$this->assertStringNotContainsString( 'NOPTINLITERALV1_', Noptin_Test_Email_Sender::$message );
		$this->assertStringNotContainsString( 'NOPTINLITERALV1_', Noptin_Test_Email_Sender::$subject );
		$this->assertStringContainsString( 'noptin_coupon_code', strtolower( Noptin_Test_Email_Sender::$message ) );
		if ( 'notification' === $family ) {
			$this->assertStringContainsString( $payload, Noptin_Test_Email_Sender::$subject );
		}
	}

	/** @return array Formats and visibility changes before the queued publication runs. */
	public static function private_notification_cases() {
		$cases = array();
		foreach ( array( 'normal', 'plain_text', 'visual' ) as $format ) {
			foreach ( array( 'password', 'draft' ) as $visibility ) {
				$cases[ "$format-$visibility" ] = array( $format, $visibility );
			}
		}
		return $cases;
	}

	/**
	 * Recheck visibility when the background action runs, rather than when it queues.
	 *
	 * @dataProvider private_notification_cases
	 * @param string $format Email format.
	 * @param string $visibility Visibility change after publication.
	 */
	public function test_post_notification_excludes_protected_or_unpublished_content( $format, $visibility ) {
		$source = $this->source( 'automation_rule_post_published', $format );
		$post = self::factory()->post->create( array( 'post_status' => 'publish', 'post_author' => $this->admin, 'post_content' => 'Private notification sentinel' ) );
		wp_update_post( array_merge( array( 'ID' => $post ), 'password' === $visibility ? array( 'post_password' => 'secret' ) : array( 'post_status' => 'draft' ) ) );
		wp_set_current_user( 0 );
		$this->process_tasks( 'noptin_force_trigger_new_post_notification', array( 'args' => wp_json_encode( array( $post ) ) ) );
		$this->process_tasks( 'noptin_run_automation_rule', array( 'primary_id' => (int) $source->get( 'automation_rule' ) ) );
		$this->assertCount( 0, $this->newsletters( $source ) );
		$this->assert_queue( 0 );
		$this->assertEmpty( Noptin_Test_Email_Sender::$recipients );
	}

	/**
	 * Process the scheduled bulk task against one real subscriber using a fake transport.
	 *
	 * @param Email $newsletter Generated newsletter.
	 */
	private function deliver_queued_newsletter( $newsletter ) {
		$id = add_noptin_subscriber( array( 'email' => 'post-background@example.test', 'status' => 'subscribed' ) );
		$this->assertNotWPError( $id );
		add_noptin_subscriber( array( 'email' => 'pending-post-background@example.test', 'status' => 'pending' ) );
		add_noptin_subscriber( array( 'email' => 'unsubscribed-post-background@example.test', 'status' => 'unsubscribed' ) );
		$this->assert_queue();
		$this->assertSame( $newsletter->id, Bulk::prepare_pending_campaign()->id, 'The fixture campaign must be first in the queue.' );
		Bulk::release_lock();
		add_filter( 'noptin_bulk_email_dispatch_next', '__return_false', PHP_INT_MAX );
		$this->assertSame( 1, $this->process_tasks( Bulk::TASK_HOOK ) );
		$this->assertSame( 1, (int) get_post_meta( $newsletter->id, '_noptin_sends', true ) );
		$this->assertNotSame( '', get_post_meta( $newsletter->id, 'completed', true ) );
		$this->assertTrue( noptin_email_campaign_sent_to( $newsletter->id, 'post-background@example.test' ) );
		$this->assertFalse( noptin_email_campaign_sent_to( $newsletter->id, 'pending-post-background@example.test' ) );
		$this->assertFalse( noptin_email_campaign_sent_to( $newsletter->id, 'unsubscribed-post-background@example.test' ) );
		$this->assertNotEmpty( Noptin_Test_Email_Sender::$recipients );
		$this->assertSame( 0, get_current_user_id() );
	}
}

Test_Post_Email_Background::capture_campaign_schema();
