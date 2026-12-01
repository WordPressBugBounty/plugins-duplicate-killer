<?php
defined( 'ABSPATH' ) || exit;

// 1. Decide whether Kadence must reject the validated submission.
add_filter(
	'kadence_blocks_advanced_form_submission_reject',
	'duplicateKiller_kadence_validate',
	20,
	4
);

// 2. Supply a message only when Duplicate Killer caused the rejection.
add_filter(
	'kadence_blocks_advanced_form_submission_reject_message',
	'duplicateKiller_kadence_reject_message',
	20,
	4
);

// 3. Save only when Kadence is about to return a successful response.
add_action(
	'kadence_blocks_forms_buffer_flushed',
	'duplicateKiller_kadence_save_success',
	20,
	2
);

// Extend the existing cookie provider registry.
add_filter(
	'duplicateKiller_cookie_providers',
	'duplicateKiller_kadence_cookie_provider'
);

/**
 * Bridge the validation and response hooks using request-local memory only.
 */
function duplicateKiller_kadence_request_context( ?array $context = null ): array {
	static $stored = array();

	if ( null !== $context ) {
		$stored = $context;
	}

	return $stored;
}

/**
 * Read field names and labels from the same block tree Kadence uses.
 */
function duplicateKiller_kadence_get_schema( int $form_id ): array {
	static $cache = array();

	if ( isset( $cache[ $form_id ] ) ) {
		return $cache[ $form_id ];
	}

	$cache[ $form_id ] = array();
	$post             = get_post( $form_id );

	if ( ! $post || 'kadence_form' !== $post->post_type ) {
		return array();
	}

	$blocks = parse_blocks( $post->post_content );

	if (
		empty( $blocks[0] ) ||
		'kadence/advanced-form' !== ( $blocks[0]['blockName'] ?? '' )
	) {
		return array();
	}

	$types = array(
		'text'      => 'text',
		'email'     => 'email',
		'telephone' => 'tel',
		'number'    => 'number',
		'url'       => 'url',
		'textarea'  => 'textarea',
		'date'      => 'date',
		'time'      => 'time',
		'select'    => 'select',
		'radio'     => 'radio',
		'checkbox'  => 'checkbox',
		'file'      => 'file',
	);

	$fields = array();
	$counts = array();

	$walk = static function ( array $children ) use (
		&$walk,
		&$fields,
		&$counts,
		$types
	): void {
		foreach ( $children as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if (
				! empty( $block['innerBlocks'] ) &&
				is_array( $block['innerBlocks'] )
			) {
				$walk( $block['innerBlocks'] );
				continue;
			}

			$block_name = $block['blockName'] ?? '';

			if (
				! is_string( $block_name ) ||
				0 !== strpos( $block_name, 'kadence/advanced-form-' )
			) {
				continue;
			}

			$type = substr(
				$block_name,
				strlen( 'kadence/advanced-form-' )
			);

			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] )
				? $block['attrs']
				: array();

			if ( ! isset( $types[ $type ] ) ) {
				continue;
			}

			// Preserve the native name used by Kadence's server-side processor.
			$name = ! empty( $attrs['inputName'] )
				? $attrs['inputName']
				: 'field' . ( $attrs['uniqueID'] ?? '' );

			if (
				! is_string( $name ) ||
				'' === $name ||
				'field' === $name
			) {
				continue;
			}

			$label = isset( $attrs['label'] ) && is_string( $attrs['label'] )
				? sanitize_text_field( $attrs['label'] )
				: '';

			$counts[ $type ] = ( $counts[ $type ] ?? 0 ) + 1;

			$fields[ $name ] = array(
				'id'    => $name,
				'label' => '' !== trim( $label )
					? $label
					: ucfirst( $type ) . ' ' . $counts[ $type ],
				'type'  => $types[ $type ],
			);
		}
	};

	$walk( $blocks[0]['innerBlocks'] ?? array() );

	$cache[ $form_id ] = $fields;

	return $fields;
}

/**
 * Preserve native errors and check only the configured Advanced Form.
 */
function duplicateKiller_kadence_validate(
	$reject,
	$form_args,
	$fields,
	$post_id
) {
	duplicateKiller_kadence_request_context( array() );

	if (
		$reject ||
		! is_array( $fields ) ||
		! is_scalar( $post_id )
	) {
		return $reject;
	}

	// Do not attach response storage outside Kadence's native submit request.
	if (
		! doing_action( 'wp_ajax_kb_process_advanced_form_submit' ) &&
		! doing_action( 'wp_ajax_nopriv_kb_process_advanced_form_submit' )
	) {
		return $reject;
	}

	$form_id = absint( $post_id );
	$options = get_option( 'Kadence_page', array() );

	if (
		$form_id <= 0 ||
		! is_array( $options ) ||
		empty( $options )
	) {
		return $reject;
	}

	$data = DuplicateKiller_Form_Normalizer::kadence_data( $fields );

	$current = DuplicateKiller_Form_Normalizer::kadence(
		$form_id,
		$data
	);

	$resolved = DuplicateKiller_Form_Config_Resolver::resolve_by_form_id(
		$options,
		$current
	);

	if ( false === $resolved ) {
		return $reject;
	}

	$config    = $resolved['form_config'];
	$form_name = (string) $resolved['option_key'];

	$ip_enabled = (
		! empty( $config['user_ip'] ) &&
		'1' === (string) $config['user_ip']
	);

	// Cross-form checks are not available in the Free plugin.
	$cross_enabled = false;

	$should_save = (
		! empty( $resolved['has_fields'] ) ||
		$ip_enabled ||
		$cross_enabled ||
		(
			! empty( $config['cookie_option'] ) &&
			'1' === (string) $config['cookie_option']
		)
	);

	if ( ! $should_save ) {
		return $reject;
	}

	$cookie = duplicateKiller_get_form_cookie_simple(
		$options,
		$form_name,
		'dk_form_cookie_kadence_'
	);

	$debug = array(
		'request_debug_id' => uniqid( 'duplicateKiller_kadence_', true ),
		'form_id'          => $form_id,
		'form_name'        => $form_name,
	);

	if ( class_exists( 'duplicateKiller_Diagnostics' ) ) {
		duplicateKiller_Diagnostics::log(
			'kadence',
			'process_start',
			array_merge(
				$debug,
				array(
					'enabled_fields' => $resolved['enabled_fields'],
					'field_keys'     => array_keys( $data ),
					'ip_enabled'     => $ip_enabled,
					'cross_enabled'  => $cross_enabled,
				)
			)
		);
	}

	// Keep IP-limit messages in Classic mode, matching existing integrations.
	$result = DuplicateKiller_IP_Limit_Checker::check(
		'Kadence',
		$form_name,
		$config,
		$debug
	);

	$reason = ! empty( $result['blocked'] ) ? 'ip_limit' : '';

	// Check enabled fields only when the IP check has not blocked submission.
	if ( '' === $reason ) {
		$result = DuplicateKiller_FieldDuplicate_Checker::check(
			'Kadence',
			$form_name,
			$resolved['enabled_fields'],
			$data,
			$cookie['form_cookie'],
			$cookie['checked_cookie'],
			$config,
			$debug
		);

		$reason = ! empty( $result['blocked'] )
			? 'duplicate_field'
			: '';
	}

	if ( '' !== $reason ) {
		$message = (string) $result['message'];

		if ( 'ip_limit' !== $reason ) {
			$message = duplicateKiller_modern_popup_maybe_add_marker(
				$message,
				'kadence',
				$config,
				$form_id,
				$form_name
			);
		}

		duplicateKiller_kadence_request_context(
			array(
				'form_id' => $form_id,
				'message' => $message,
				'blocked' => true,
			)
		);

		if ( class_exists( 'duplicateKiller_Diagnostics' ) ) {
			duplicateKiller_Diagnostics::log(
				'kadence',
				'submission_blocked',
				array_merge(
					$debug,
					array( 'reason' => $reason )
				)
			);
		}

		return true;
	}

	// Arm storage only after all Duplicate Killer checks have passed.
	duplicateKiller_kadence_request_context(
		array(
			'form_id'     => $form_id,
			'form_name'   => $form_name,
			'data'        => DuplicateKiller_Form_Normalizer::kadence_data(
				$fields,
				true
			),
			'form_cookie' => $cookie['form_cookie'],
			'ip_enabled'  => $ip_enabled,
			'debug'       => $debug,
			'ready'       => true,
		)
	);

	return $reject;
}

/**
 * Kadence concatenates this message into HTML, so escape it at this boundary.
 */
function duplicateKiller_kadence_reject_message(
	$message,
	$form_args,
	$fields,
	$post_id
) {
	$context = duplicateKiller_kadence_request_context();

	if (
		! empty( $context['blocked'] ) &&
		is_scalar( $post_id ) &&
		(int) $context['form_id'] === absint( $post_id )
	) {
		return esc_html( $context['message'] );
	}

	return $message;
}

/**
 * The shared buffer hook is not sufficient without our Advanced Form context.
 */
function duplicateKiller_kadence_save_success(
	$buffer,
	$is_error
): void {
	$context = duplicateKiller_kadence_request_context();

	// Consume context before saving so a second buffer event cannot save twice.
	duplicateKiller_kadence_request_context( array() );

	if ( empty( $context['ready'] ) ) {
		return;
	}

	if (
		false !== $is_error ||
		(
			! doing_action( 'wp_ajax_kb_process_advanced_form_submit' ) &&
			! doing_action( 'wp_ajax_nopriv_kb_process_advanced_form_submit' )
		)
	) {
		if ( class_exists( 'duplicateKiller_Diagnostics' ) ) {
			duplicateKiller_Diagnostics::log(
				'kadence',
				'save_skipped_native_error',
				$context['debug']
			);
		}

		return;
	}

	DuplicateKiller_Submission_Storage::save(
		'Kadence',
		$context['form_name'],
		$context['data'],
		$context['form_cookie'],
		true,
		$context['ip_enabled'],
		array(),
		array(),
		$context['debug']
	);
}

/**
 * Reuse the existing settings renderer; file fields are stored, not checked.
 */
function duplicateKiller_kadence_get_forms(): array {
	if ( ! post_type_exists( 'kadence_form' ) ) {
		return array();
	}

	$posts = get_posts(
		array(
			'post_type'      => 'kadence_form',
			'post_status'    => array(
				'publish',
				'draft',
				'pending',
				'private',
				'future',
			),
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'DESC',
		)
	);

	$forms = array();

	foreach ( $posts as $post ) {
		$fields = array_filter(
			duplicateKiller_kadence_get_schema( (int) $post->ID ),
			static function ( $field ) {
				return 'file' !== $field['type'];
			}
		);

		$title = sanitize_text_field( $post->post_title );
		$key   = ( '' !== $title ? $title : 'Kadence' ) . '.' . $post->ID;

		$forms[ $key ] = array(
			'form_id'   => (int) $post->ID,
			'form_name' => $key,
			'fields'    => array_values( $fields ),
		);
	}

	return $forms;
}

function duplicateKiller_kadence_validate_input( $input ) {
	return duplicateKiller_sanitize_forms_option(
		$input,
		'Kadence_page',
		'Kadence_page',
		array(),
		'Kadence'
	);
}

function duplicateKiller_kadence_description(): void {
	if ( post_type_exists( 'kadence_form' ) ) {
		echo '<h3><strong>' .
			esc_html__( 'Kadence Blocks plugin is activated!', 'duplicate-killer' ) .
			'</strong></h3>';

		echo '<p class="description">' .
			esc_html__( 'Supports Kadence Form (Adv). Test connected integrations before going live.', 'duplicate-killer' ) .
			'</p>';

		return;
	}

	echo '<h3><strong>' .
		esc_html__( 'Kadence Blocks plugin is not activated! Please activate it to continue.', 'duplicate-killer' ) .
		'</strong></h3>';
}

function duplicateKiller_kadence_select_form_tag_callback( $args ): void {
	duplicateKiller_render_forms_overview(
		array(
			'option_name'   => 'Kadence_page',
			'db_plugin_key' => 'Kadence',
			'plugin_label'  => 'Kadence Forms',
			'forms'        => duplicateKiller_kadence_get_forms(),
		)
	);
}

/**
 * Add this provider without changing the common cookie loader.
 */
function duplicateKiller_kadence_cookie_provider( $providers ) {
	if ( ! is_array( $providers ) ) {
		return $providers;
	}

	$options  = get_option( 'Kadence_page', array() );
	$defaults = duplicateKiller_get_form_defaults();
	$days     = array();

	foreach ( is_array( $options ) ? $options : array() as $config ) {
		if (
			! is_array( $config ) ||
			empty( $config['form_id'] ) ||
			! is_scalar( $config['form_id'] ) ||
			empty( $config['cookie_option'] ) ||
			'1' !== (string) $config['cookie_option']
		) {
			continue;
		}

		$form_id = absint( $config['form_id'] );

		if ( $form_id > 0 ) {
			$days[ $form_id ] = max(
				1,
				absint(
					$config['cookie_option_days'] ??
					$defaults['cookie_option_days']
				)
			);
		}
	}

	$providers['kadence'] = array(
		'enabled'       => ! empty( $days ),
		'per_form_days' => $days,
		'cookie_prefix'=> 'dk_form_cookie_kadence_',
		'selector'      => 'form.kb-advanced-form',
	);

	return $providers;
}