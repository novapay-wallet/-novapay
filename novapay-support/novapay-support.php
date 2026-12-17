<?php
/**
 * Plugin Name: NovaPay Support
 * Description: Atendimento ao cliente com caixa de entrada privada, histórico de conversas e widget para WordPress.
 * Version: 1.0.1
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Text Domain: novapay-support
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class NovaPay_Support {
	const VERSION = '1.0.1';
	const REST_NAMESPACE = 'novapay/v1';
	const TOKEN_LIFETIME = 30 * DAY_IN_SECONDS;

	/**
	 * Register WordPress hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_frontend_assets' ) );
		add_shortcode( 'novapay_support', array( __CLASS__, 'render_widget' ) );
	}

	/**
	 * Create the plugin's tables.
	 */
	public static function activate() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$conversations   = self::conversations_table();
		$messages        = self::messages_table();

		$conversations_sql = "CREATE TABLE {$conversations} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			customer_name varchar(190) NOT NULL,
			customer_email varchar(190) NOT NULL,
			subject varchar(190) NOT NULL,
			access_hash char(64) NOT NULL,
			access_expires_at datetime NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'open',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status_updated (status,updated_at),
			KEY access_hash (access_hash)
		) ENGINE=InnoDB {$charset_collate};";

		$messages_sql = "CREATE TABLE {$messages} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			conversation_id bigint(20) unsigned NOT NULL,
			sender_role varchar(20) NOT NULL,
			sender_name varchar(190) NOT NULL,
			body text NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY conversation_message (conversation_id,id),
			KEY sender_role (sender_role)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $conversations_sql );
		dbDelta( $messages_sql );
		update_option( 'novapay_support_db_version', self::VERSION );
	}

	/**
	 * Register public customer routes and administrator-only routes.
	 */
	public static function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/conversations',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'create_conversation' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/customer/thread',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'get_customer_thread' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/customer/reply',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'customer_reply' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/admin/conversations',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'list_conversations' ),
				'permission_callback' => array( __CLASS__, 'can_manage_inbox' ),
				'args'                => array(
					'status' => array(
						'default'           => 'open',
						'sanitize_callback' => 'sanitize_key',
					),
					'page' => array(
						'default'           => 1,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/admin/conversations/(?P<id>\d+)/messages',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_admin_messages' ),
				'permission_callback' => array( __CLASS__, 'can_manage_inbox' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/admin/conversations/(?P<id>\d+)/reply',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'admin_reply' ),
				'permission_callback' => array( __CLASS__, 'can_manage_inbox' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/admin/conversations/(?P<id>\d+)/status',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'update_status' ),
				'permission_callback' => array( __CLASS__, 'can_manage_inbox' ),
			)
		);
	}

	/**
	 * Gate all inbox routes behind WordPress administrator capability checks.
	 *
	 * @return bool
	 */
	public static function can_manage_inbox() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Add the private inbox to the WordPress dashboard.
	 */
	public static function register_admin_page() {
		add_menu_page(
			__( 'Caixa de entrada NovaPay', 'novapay-support' ),
			__( 'Atendimento', 'novapay-support' ),
			'manage_options',
			'novapay-support',
			array( __CLASS__, 'render_admin_page' ),
			'dashicons-format-chat',
			26
		);
	}

	/**
	 * Render the inbox mount point.
	 */
	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Você não tem permissão para acessar esta página.', 'novapay-support' ) );
		}

		echo '<div class="wrap nps-wp-wrap"><div id="nps-admin-app" class="nps-app" data-nps-app="admin"></div></div>';
	}

	/**
	 * Render the customer widget shortcode.
	 *
	 * @return string
	 */
	public static function render_widget() {
		return '<div class="nps-app nps-customer" data-nps-app="customer"></div>';
	}

	/**
	 * Load customer assets before the theme renders its header.
	 */
	public static function enqueue_frontend_assets() {
		$queried_object = get_queried_object();

		if ( $queried_object instanceof WP_Post && has_shortcode( $queried_object->post_content, 'novapay_support' ) ) {
			self::enqueue_app_assets( 'customer', get_permalink( $queried_object ) );
		}
	}

	/**
	 * Enqueue the administrator interface only on this plugin's page.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue_admin_assets( $hook ) {
		if ( 'toplevel_page_novapay-support' !== $hook ) {
			return;
		}

		self::enqueue_app_assets( 'admin' );
	}

	/**
	 * Load shared assets and a context-specific API configuration.
	 *
	 * @param string $mode Either "admin" or "customer".
	 */
	private static function enqueue_app_assets( $mode, $widget_url = '' ) {
		wp_enqueue_style(
			'novapay-support',
			plugin_dir_url( __FILE__ ) . 'assets/novapay-support.css',
			array(),
			self::VERSION
		);
		wp_enqueue_script(
			'novapay-support',
			plugin_dir_url( __FILE__ ) . 'assets/novapay-support.js',
			array(),
			self::VERSION,
			true
		);

		$config = array(
			'mode'     => $mode,
			'apiUrl'   => esc_url_raw( rest_url( self::REST_NAMESPACE . '/' ) ),
			'restNonce' => 'admin' === $mode ? wp_create_nonce( 'wp_rest' ) : '',
			'widgetUrl' => 'customer' === $mode && $widget_url ? esc_url_raw( $widget_url ) : '',
			'strings'  => self::strings(),
		);

		$config_json = wp_json_encode(
			$config,
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		wp_add_inline_script(
			'novapay-support',
			'window.NovaPaySupportConfig = ' . $config_json . ';',
			'before'
		);
	}

	/**
	 * UI strings used by the browser app.
	 *
	 * @return array<string,string>
	 */
	private static function strings() {
		return array(
			'loading'             => __( 'Carregando…', 'novapay-support' ),
			'loadMore'            => __( 'Carregar mais conversas', 'novapay-support' ),
			'networkError'        => __( 'Não foi possível conectar. Verifique sua conexão e tente novamente.', 'novapay-support' ),
			'name'                => __( 'Seu nome', 'novapay-support' ),
			'email'               => __( 'E-mail', 'novapay-support' ),
			'subject'             => __( 'Assunto', 'novapay-support' ),
			'message'             => __( 'Como podemos ajudar?', 'novapay-support' ),
			'sendMessage'         => __( 'Enviar mensagem', 'novapay-support' ),
			'newConversation'     => __( 'Iniciar atendimento', 'novapay-support' ),
			'conversationCreated' => __( 'Atendimento iniciado. Você pode continuar esta conversa nesta sessão do navegador.', 'novapay-support' ),
			'conversationClosed'  => __( 'Este atendimento foi encerrado.', 'novapay-support' ),
			'open'                => __( 'Aberta', 'novapay-support' ),
			'closed'              => __( 'Encerrada', 'novapay-support' ),
			'adminTitle'          => __( 'Atendimento NovaPay', 'novapay-support' ),
			'adminSubtitle'       => __( 'Conversas de clientes em um só lugar.', 'novapay-support' ),
			'openTickets'         => __( 'Abertas', 'novapay-support' ),
			'allTickets'          => __( 'Todas', 'novapay-support' ),
			'closedTickets'       => __( 'Encerradas', 'novapay-support' ),
			'noConversations'     => __( 'Nenhuma conversa por aqui.', 'novapay-support' ),
			'chooseConversation'  => __( 'Selecione uma conversa para ver o histórico.', 'novapay-support' ),
			'adminReply'          => __( 'Escreva sua resposta…', 'novapay-support' ),
			'reply'               => __( 'Responder', 'novapay-support' ),
			'closeConversation'   => __( 'Encerrar atendimento', 'novapay-support' ),
			'reopenConversation'  => __( 'Reabrir atendimento', 'novapay-support' ),
			'enableNotifications' => __( 'Ativar notificações', 'novapay-support' ),
			'notificationDenied'  => __( 'As notificações estão bloqueadas nas permissões do navegador.', 'novapay-support' ),
			'customer'            => __( 'Cliente', 'novapay-support' ),
			'agent'               => __( 'Equipe NovaPay', 'novapay-support' ),
			'website'             => __( 'Deixe este campo vazio.', 'novapay-support' ),
			'messageSent'         => __( 'Mensagem enviada.', 'novapay-support' ),
			'loadingThread'       => __( 'Carregando conversa…', 'novapay-support' ),
		);
	}

	/**
	 * Create a customer conversation and issue a one-time-displayed access token.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_conversation( $request ) {
		global $wpdb;

		$data = self::request_data( $request );
		if ( ! empty( $data['website'] ) ) {
			return self::error( __( 'Não foi possível iniciar o atendimento.', 'novapay-support' ), 400 );
		}
		if ( ! self::allow_request( 'create', 5, 10 * MINUTE_IN_SECONDS ) ) {
			return self::error( __( 'Muitas tentativas. Aguarde alguns minutos e tente novamente.', 'novapay-support' ), 429 );
		}

		$name    = isset( $data['name'] ) ? sanitize_text_field( $data['name'] ) : '';
		$email   = isset( $data['email'] ) ? sanitize_email( $data['email'] ) : '';
		$subject = isset( $data['subject'] ) ? sanitize_text_field( $data['subject'] ) : '';
		$body    = isset( $data['message'] ) ? sanitize_textarea_field( $data['message'] ) : '';

		if ( '' === $name || self::text_length( $name ) > 190 || ! is_email( $email ) || self::text_length( $email ) > 190 || '' === $subject || self::text_length( $subject ) > 190 || '' === $body || self::text_length( $body ) > 5000 ) {
			return self::error( __( 'Confira seus dados. A mensagem deve ter até 5.000 caracteres.', 'novapay-support' ), 400 );
		}

		try {
			$token = bin2hex( random_bytes( 32 ) );
		} catch ( Throwable $exception ) {
			return self::error( __( 'Não foi possível iniciar o atendimento agora.', 'novapay-support' ), 500 );
		}

		$now            = gmdate( 'Y-m-d H:i:s' );
		$expires        = gmdate( 'Y-m-d H:i:s', time() + self::TOKEN_LIFETIME );
		$conversations  = self::conversations_table();
		$messages       = self::messages_table();
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return self::error( __( 'Não foi possível iniciar o atendimento agora.', 'novapay-support' ), 500 );
		}
		$conversation_saved = $wpdb->insert(
			$conversations,
			array(
				'customer_name'     => $name,
				'customer_email'    => $email,
				'subject'           => $subject,
				'access_hash'       => hash( 'sha256', $token ),
				'access_expires_at' => $expires,
				'status'            => 'open',
				'created_at'        => $now,
				'updated_at'        => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $conversation_saved ) {
			$wpdb->query( 'ROLLBACK' );
			return self::error( __( 'Não foi possível salvar seu atendimento.', 'novapay-support' ), 500 );
		}

		$conversation_id = (int) $wpdb->insert_id;
		$message_saved   = $wpdb->insert(
			$messages,
			array(
				'conversation_id' => $conversation_id,
				'sender_role'     => 'customer',
				'sender_name'     => $name,
				'body'            => $body,
				'created_at'      => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);

		if ( false === $message_saved ) {
			$wpdb->query( 'ROLLBACK' );
			return self::error( __( 'Não foi possível salvar sua mensagem.', 'novapay-support' ), 500 );
		}

		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return self::error( __( 'Não foi possível salvar seu atendimento.', 'novapay-support' ), 500 );
		}
		$widget_url = isset( $data['widget_url'] ) && is_string( $data['widget_url'] ) ? esc_url_raw( $data['widget_url'] ) : '';
		$ticket_url = self::customer_ticket_url( $token, $conversation_id, $widget_url );
		$email_sent = wp_mail(
			$email,
			sprintf( __( 'Atendimento NovaPay #%d', 'novapay-support' ), $conversation_id ),
			sprintf(
				__( "Recebemos sua mensagem para o atendimento NovaPay #%1\$d.\n\nAcompanhe e responda por este link (válido por 30 dias):\n%2\$s\n\nSe você não solicitou este atendimento, ignore este e-mail.", 'novapay-support' ),
				$conversation_id,
				$ticket_url
			),
			array( 'Content-Type: text/plain; charset=UTF-8' )
		);

		return new WP_REST_Response(
			array(
				'id'         => $conversation_id,
				'token'      => $token,
				'expires_at' => $expires,
				'email_sent' => (bool) $email_sent,
			),
			201
		);
	}

	/**
	 * Create a same-site email link with the bearer token in the URL fragment.
	 *
	 * @param string $token Conversation access token.
	 * @param int    $conversation_id Conversation identifier.
	 * @return string
	 */
	private static function customer_ticket_url( $token, $conversation_id, $widget_url = '' ) {
		$home_url   = home_url( '/' );
		$referer    = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$page_url   = $widget_url ? wp_validate_redirect( $widget_url, $home_url ) : ( $referer ? wp_validate_redirect( $referer, $home_url ) : $home_url );
		$home_parts = wp_parse_url( $home_url );
		$page_parts = wp_parse_url( $page_url );

		if ( ! is_array( $home_parts ) || ! is_array( $page_parts ) || strtolower( $home_parts['host'] ?? '' ) !== strtolower( $page_parts['host'] ?? '' ) || strtolower( $home_parts['scheme'] ?? '' ) !== strtolower( $page_parts['scheme'] ?? '' ) || ( $home_parts['port'] ?? null ) !== ( $page_parts['port'] ?? null ) ) {
			$page_url = $home_url;
		} else {
			$origin = $home_parts['scheme'] . '://' . $home_parts['host'];
			if ( isset( $home_parts['port'] ) ) {
				$origin .= ':' . (int) $home_parts['port'];
			}
			$query_args = array();
			if ( isset( $page_parts['query'] ) ) {
				parse_str( $page_parts['query'], $referer_args );
				foreach ( array( 'page_id', 'p' ) as $key ) {
					if ( isset( $referer_args[ $key ] ) && ctype_digit( (string) $referer_args[ $key ] ) ) {
						$query_args[ $key ] = (int) $referer_args[ $key ];
					}
				}
			}
			$page_url = $origin . ( $page_parts['path'] ?? '/' );
			if ( $query_args ) {
				$page_url .= '?' . http_build_query( $query_args );
			}
		}

		return $page_url . '#nps-ticket=' . rawurlencode( $conversation_id . '.' . $token );
	}

	/**
	 * Read a customer conversation using its secret token.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_customer_thread( $request ) {
		$data         = self::request_data( $request );
		$conversation = self::customer_conversation( $data );
		if ( is_wp_error( $conversation ) ) {
			return $conversation;
		}

		return new WP_REST_Response(
			array(
				'id'        => (int) $conversation->id,
				'subject'   => $conversation->subject,
				'status'    => $conversation->status,
				'messages'  => self::messages_for_conversation( (int) $conversation->id ),
				'updatedAt' => $conversation->updated_at,
			)
		);
	}

	/**
	 * Add a message to an authenticated customer conversation.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function customer_reply( $request ) {
		global $wpdb;

		$data         = self::request_data( $request );
		$conversation = self::customer_conversation( $data );
		if ( is_wp_error( $conversation ) ) {
			return $conversation;
		}
		if ( 'closed' === $conversation->status ) {
			return self::error( __( 'Este atendimento foi encerrado. Inicie uma nova conversa para receber ajuda.', 'novapay-support' ), 409 );
		}
		if ( ! self::allow_request( 'reply', 20, 10 * MINUTE_IN_SECONDS ) ) {
			return self::error( __( 'Muitas mensagens. Aguarde alguns minutos e tente novamente.', 'novapay-support' ), 429 );
		}

		$body = isset( $data['message'] ) ? sanitize_textarea_field( $data['message'] ) : '';
		if ( '' === $body || self::text_length( $body ) > 5000 ) {
			return self::error( __( 'Escreva uma mensagem de até 5.000 caracteres.', 'novapay-support' ), 400 );
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return self::error( __( 'Não foi possível enviar sua mensagem.', 'novapay-support' ), 500 );
		}
		$saved = $wpdb->insert(
			self::messages_table(),
			array(
				'conversation_id' => (int) $conversation->id,
				'sender_role'     => 'customer',
				'sender_name'     => $conversation->customer_name,
				'body'            => $body,
				'created_at'      => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
		if ( false === $saved ) {
			$wpdb->query( 'ROLLBACK' );
			return self::error( __( 'Não foi possível enviar sua mensagem.', 'novapay-support' ), 500 );
		}

		$updated = $wpdb->update(
			self::conversations_table(),
			array(
				'status'     => 'open',
				'updated_at' => $now,
			),
			array( 'id' => (int) $conversation->id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		if ( false === $updated || false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return self::error( __( 'Não foi possível enviar sua mensagem.', 'novapay-support' ), 500 );
		}

		return new WP_REST_Response( array( 'id' => (int) $wpdb->insert_id ), 201 );
	}

	/**
	 * List conversations for authorized inbox users.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function list_conversations( $request ) {
		global $wpdb;

		$status = $request->get_param( 'status' );
		if ( ! in_array( $status, array( 'open', 'closed', 'all' ), true ) ) {
			return self::error( __( 'Filtro de atendimento inválido.', 'novapay-support' ), 400 );
		}
		$page   = max( 1, min( 1000, absint( $request->get_param( 'page' ) ) ) );
		$offset = ( $page - 1 ) * 100;

		$conversations = self::conversations_table();
		$messages      = self::messages_table();
		$select        = "SELECT c.id, c.customer_name, c.customer_email, c.subject, c.status, c.created_at, c.updated_at,
			(SELECT m.id FROM {$messages} m WHERE m.conversation_id = c.id ORDER BY m.id DESC LIMIT 1) AS last_message_id,
			(SELECT m.sender_role FROM {$messages} m WHERE m.conversation_id = c.id ORDER BY m.id DESC LIMIT 1) AS last_sender,
			(SELECT m.body FROM {$messages} m WHERE m.conversation_id = c.id ORDER BY m.id DESC LIMIT 1) AS last_message
			FROM {$conversations} c";

		if ( 'all' === $status ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( $select . ' ORDER BY c.updated_at DESC, c.id DESC LIMIT %d OFFSET %d', 100, $offset )
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare( $select . ' WHERE c.status = %s ORDER BY c.updated_at DESC, c.id DESC LIMIT %d OFFSET %d', $status, 100, $offset )
			);
		}

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'id'             => (int) $row->id,
				'name'           => $row->customer_name,
				'email'          => $row->customer_email,
				'subject'        => $row->subject,
				'status'         => $row->status,
				'createdAt'      => $row->created_at,
				'updatedAt'      => $row->updated_at,
				'lastMessageId'  => (int) $row->last_message_id,
				'lastSender'     => $row->last_sender,
				'lastMessage'    => $row->last_message,
			);
		}

		return new WP_REST_Response(
			array(
				'items'    => $items,
				'page'     => $page,
				'hasMore'  => count( $items ) === 100,
			)
		);
	}

	/**
	 * Read a conversation history for inbox users.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_admin_messages( $request ) {
		$id = absint( $request['id'] );
		if ( ! self::conversation_exists( $id ) ) {
			return self::error( __( 'Atendimento não encontrado.', 'novapay-support' ), 404 );
		}

		return new WP_REST_Response( self::messages_for_conversation( $id ) );
	}

	/**
	 * Send a reply from the current authenticated administrator.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function admin_reply( $request ) {
		global $wpdb;

		$id = absint( $request['id'] );
		if ( ! self::conversation_exists( $id ) ) {
			return self::error( __( 'Atendimento não encontrado.', 'novapay-support' ), 404 );
		}

		$data = self::request_data( $request );
		$body = isset( $data['message'] ) ? sanitize_textarea_field( $data['message'] ) : '';
		if ( '' === $body || self::text_length( $body ) > 5000 ) {
			return self::error( __( 'Escreva uma mensagem de até 5.000 caracteres.', 'novapay-support' ), 400 );
		}

		$user = wp_get_current_user();
		$now  = gmdate( 'Y-m-d H:i:s' );
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return self::error( __( 'Não foi possível enviar sua resposta.', 'novapay-support' ), 500 );
		}
		$saved = $wpdb->insert(
			self::messages_table(),
			array(
				'conversation_id' => $id,
				'sender_role'     => 'admin',
				'sender_name'     => $user->display_name,
				'body'            => $body,
				'created_at'      => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
		if ( false === $saved ) {
			$wpdb->query( 'ROLLBACK' );
			return self::error( __( 'Não foi possível enviar sua resposta.', 'novapay-support' ), 500 );
		}

		$updated = $wpdb->update(
			self::conversations_table(),
			array( 'updated_at' => $now ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);
		if ( false === $updated || false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return self::error( __( 'Não foi possível enviar sua resposta.', 'novapay-support' ), 500 );
		}

		return new WP_REST_Response( array( 'id' => (int) $wpdb->insert_id ), 201 );
	}

	/**
	 * Change a conversation's open/closed state.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update_status( $request ) {
		global $wpdb;

		$id = absint( $request['id'] );
		if ( ! self::conversation_exists( $id ) ) {
			return self::error( __( 'Atendimento não encontrado.', 'novapay-support' ), 404 );
		}

		$data   = self::request_data( $request );
		$status = isset( $data['status'] ) ? sanitize_key( $data['status'] ) : '';
		if ( ! in_array( $status, array( 'open', 'closed' ), true ) ) {
			return self::error( __( 'Status de atendimento inválido.', 'novapay-support' ), 400 );
		}

		$updated = $wpdb->update(
			self::conversations_table(),
			array(
				'status'     => $status,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			return self::error( __( 'Não foi possível atualizar o atendimento.', 'novapay-support' ), 500 );
		}

		return new WP_REST_Response( array( 'id' => $id, 'status' => $status ) );
	}

	/**
	 * Validate a customer's bearer token without exposing it in a URL.
	 *
	 * @param array $data Request payload.
	 * @return object|WP_Error
	 */
	private static function customer_conversation( $data ) {
		global $wpdb;

		$id    = isset( $data['id'] ) ? absint( $data['id'] ) : 0;
		$token = isset( $data['token'] ) && is_string( $data['token'] ) ? strtolower( trim( $data['token'] ) ) : '';
		if ( ! $id || ! preg_match( '/\A[a-f0-9]{64}\z/', $token ) ) {
			return self::error( __( 'Acesso ao atendimento inválido ou expirado.', 'novapay-support' ), 403 );
		}

		$conversation = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, customer_name, subject, status, access_hash, access_expires_at, updated_at FROM ' . self::conversations_table() . ' WHERE id = %d',
				$id
			)
		);
		if ( ! $conversation || ! hash_equals( $conversation->access_hash, hash( 'sha256', $token ) ) || strtotime( $conversation->access_expires_at . ' UTC' ) <= time() ) {
			return self::error( __( 'Acesso ao atendimento inválido ou expirado.', 'novapay-support' ), 403 );
		}

		return $conversation;
	}

	/**
	 * Return sanitized message fields for the browser.
	 *
	 * @param int $conversation_id Conversation identifier.
	 * @return array<int,array<string,mixed>>
	 */
	private static function messages_for_conversation( $conversation_id ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, sender_role, sender_name, body, created_at FROM ' . self::messages_table() . ' WHERE conversation_id = %d ORDER BY id ASC',
				$conversation_id
			)
		);
		$messages = array();
		foreach ( $rows as $row ) {
			$messages[] = array(
				'id'        => (int) $row->id,
				'role'      => $row->sender_role,
				'name'      => $row->sender_name,
				'body'      => $row->body,
				'createdAt' => $row->created_at,
			);
		}

		return $messages;
	}

	/**
	 * Check whether a conversation exists.
	 *
	 * @param int $id Conversation identifier.
	 * @return bool
	 */
	private static function conversation_exists( $id ) {
		global $wpdb;

		return (bool) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM ' . self::conversations_table() . ' WHERE id = %d', $id )
		);
	}

	/**
	 * Normalize JSON and form request payloads.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return array
	 */
	private static function request_data( $request ) {
		$data = $request->get_json_params();
		if ( ! is_array( $data ) ) {
			$data = $request->get_body_params();
		}

		return is_array( $data ) ? wp_unslash( $data ) : array();
	}

	/**
	 * Apply a short-lived per-IP limit to unauthenticated write actions.
	 *
	 * @param string $scope Limiter scope.
	 * @param int    $limit Maximum requests in the time window.
	 * @param int    $window Time window in seconds.
	 * @return bool
	 */
	private static function allow_request( $scope, $limit, $window ) {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = 'nps_' . hash( 'sha256', $scope . '|' . $ip );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}

		set_transient( $key, $count + 1, $window );
		return true;
	}

	/**
	 * Count UTF-8 characters without requiring the optional mbstring extension.
	 *
	 * @param string $value Input string.
	 * @return int
	 */
	private static function text_length( $value ) {
		$count = preg_match_all( '/./us', $value );
		return false === $count ? PHP_INT_MAX : $count;
	}

	/**
	 * Format a REST error with an explicit HTTP status.
	 *
	 * @param string $message Error message.
	 * @param int    $status HTTP status.
	 * @return WP_Error
	 */
	private static function error( $message, $status ) {
		return new WP_Error( 'novapay_support_error', $message, array( 'status' => $status ) );
	}

	/**
	 * Resolve the plugin's prefixed table names.
	 *
	 * @return string
	 */
	private static function conversations_table() {
		global $wpdb;
		return $wpdb->prefix . 'novapay_conversations';
	}

	/**
	 * Resolve the plugin's prefixed table names.
	 *
	 * @return string
	 */
	private static function messages_table() {
		global $wpdb;
		return $wpdb->prefix . 'novapay_messages';
	}
}

register_activation_hook( __FILE__, array( 'NovaPay_Support', 'activate' ) );
NovaPay_Support::init();
