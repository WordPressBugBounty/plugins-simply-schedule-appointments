<?php
/**
 * Simply Schedule Appointments REST Middleware.
 *
 * Sanitizes incoming SSA REST requests, and refuses redirected ones, before any controller callback runs.
 *
 * @package Simply_Schedule_Appointments
 */

class SSA_REST_Middleware {
	/**
	 * Parameter keys that are strictly internal and must never be accepted
	 * from an incoming HTTP request, regardless of method or content type.
	 *
	 * @var string[]
	 */
	const FORBIDDEN_REQUEST_PARAMS = array(
		'append_where_sql',
	);

	protected $plugin = null;

	public function __construct( $plugin ) {
		$this->plugin = $plugin;
		$this->hooks();
	}

	public function hooks() {
		add_filter( 'rest_pre_dispatch', array( $this, 'handle' ), 10, 3 );
	}

	/**
	 * Strip internal-only parameters from every incoming REST request, and refuse
	 * a redirected SSA request (see is_redirected_ssa_request()).
	 *
	 * The strip runs for all routes, not just SSA-namespaced ones. Gating it on
	 * the request route is unsafe: WP matches routes case-insensitively, so a
	 * route filter like '/ssa/' is bypassed by requesting '/SSA/...', which lets
	 * a forbidden key (e.g. append_where_sql) survive into a controller and be
	 * concatenated into SQL. These keys are never legitimate on any HTTP request,
	 * so stripping unconditionally makes that bypass class unreachable.
	 *
	 * WP_REST_Request::offsetUnset removes the key from every parameter source
	 * (URL, GET, POST, JSON body, form-urlencoded body, defaults), so by the
	 * time any controller calls $request->get_params() or $request->get_param(),
	 * the forbidden key is gone — regardless of HTTP method or content type.
	 *
	 * @param mixed           $result  Response to replace the requested version with.
	 * @param WP_REST_Server  $server  Server instance.
	 * @param WP_REST_Request $request Request used to generate the response.
	 * @return mixed
	 */
	public function handle( $result, $server, $request ) {
		if ( ! ( $request instanceof WP_REST_Request ) ) {
			return $result;
		}

		foreach ( self::FORBIDDEN_REQUEST_PARAMS as $forbidden ) {
			unset( $request[ $forbidden ] );
		}

		if ( $this->is_redirected_ssa_request( $request ) ) {
			return new WP_Error(
				'ssa_redirected_request',
				__( 'This request was changed to reach another route or method, so it was refused.', 'simply-schedule-appointments' ),
				array( 'status' => 400 )
			);
		}

		return $result;
	}

	/**
	 * Whether a browser request sent to an SSA address is answered by another route or method.
	 *
	 * WordPress reads rest_route and _method from the query of any REST address, and rest_route
	 * from a form body too, so an SSA address built from untrusted input, such as an id or a
	 * query key taken from a crafted link, can run another route or method with the signed-in
	 * user's nonce. A rest_route naming the address's own route is let through, because some
	 * hosts rewrite /wp-json/ into one. Only what the browser sent is read, never the request
	 * being dispatched, so a request other code dispatches inside an ordinary one still runs.
	 * Only requests carrying a nonce, in the X-WP-Nonce header or as _wpnonce, are checked:
	 * the others run without the cookie login, and server integrations may use _method
	 * legitimately.
	 *
	 * @param WP_REST_Request $request Request about to be dispatched.
	 * @return bool
	 */
	protected function is_redirected_ssa_request( WP_REST_Request $request ) {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- read-only: these values are only compared, to refuse the request, and WordPress verifies the nonce itself.
		if ( ( ! $request->get_header( 'X-WP-Nonce' ) && ! isset( $_REQUEST['_wpnonce'] ) ) || empty( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}

		$path   = (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
		$prefix = '/' . rest_get_url_prefix();
		if ( false === stripos( urldecode( $path ), $prefix . '/ssa/' ) ) {
			return false;
		}

		if ( isset( $_GET['_method'] ) ) {
			return true;
		}

		// WordPress takes rest_route from a form body first, then from the query.
		$named = isset( $_POST['rest_route'] ) ? $_POST['rest_route'] : ( isset( $_GET['rest_route'] ) ? $_GET['rest_route'] : null );
		// phpcs:enable
		if ( ! is_string( $named ) ) {
			return false;
		}

		// A rewriting host may pass the address's own route on decoded.
		$named = untrailingslashit( wp_unslash( $named ) );
		foreach ( array( $path, urldecode( $path ) ) as $sent ) {
			$at = stripos( $sent, $prefix . '/' );
			if ( false !== $at && 0 === strcasecmp( $named, untrailingslashit( substr( $sent, $at + strlen( $prefix ) ) ) ) ) {
				return false;
			}
		}

		return true;
	}
}
