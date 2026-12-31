<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Plugin Name: dashboard-wp-cli
 * Plugin URI:
 * Description: WP-CLI Plugin For WordPress.
 * Version: 1.2.3
 * Author:
 * Author URI:
 * License: GPLv2 or later
 *
 * @package DashboardWPCLI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting
error_reporting( E_ERROR | E_PARSE );

/**
 * WP-CLI Dashboard plugin main class.
 */
class DashboardWPCLI {

	/**
	 * Constructor: register hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'wp_ajax_execute_wpcli', array( $this, 'execute_wpcli_command' ) );
		add_action( 'wp_ajax_download_wpcli', array( $this, 'download_wpcli_phar' ) );
		add_action( 'wp_ajax_cleanup_exports', array( $this, 'cleanup_exports_directory' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'admin_init', array( $this, 'cleanup_on_page_change' ) );
	}

	/**
	 * Return the capability required to use the dashboard.
	 *
	 * WP-CLI はネットワーク全体（全サイト・全ユーザー・特権管理者・プラグイン）を操作できるため、
	 * マルチサイトではサイト管理者（manage_options）ではなく特権管理者のみに限定する.
	 *
	 * @return string
	 */
	private function get_required_capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Register the admin menu page.
	 */
	public function add_admin_menu() {
		add_management_page(
			'WP-CLI Dashboard',
			'WP-CLI',
			$this->get_required_capability(),
			'dashboard-wpcli',
			array( $this, 'admin_page' )
		);
	}

	/**
	 * Enqueue plugin scripts and styles.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_scripts( $hook ) {
		if ( 'tools_page_dashboard-wpcli' !== $hook ) {
			return;
		}

		$plugin_url  = plugin_dir_url( __FILE__ );
		$plugin_path = plugin_dir_path( __FILE__ );

		wp_enqueue_style(
			'dashboard-wpcli-admin',
			$plugin_url . 'assets/css/admin.css',
			array(),
			filemtime( $plugin_path . 'assets/css/admin.css' )
		);

		wp_enqueue_script(
			'dashboard-wpcli-admin',
			$plugin_url . 'assets/js/admin.js',
			array( 'jquery' ),
			filemtime( $plugin_path . 'assets/js/admin.js' ),
			true
		);

		wp_localize_script(
			'dashboard-wpcli-admin',
			'wpcli_ajax',
			array(
				'ajax_url'      => admin_url( 'admin-ajax.php' ),
				'nonce'         => wp_create_nonce( 'wpcli_nonce' ),
				'cleanup_nonce' => wp_create_nonce( 'wpcli_cleanup_nonce' ),
			)
		);
	}

	/**
	 * Render the admin page.
	 */
	public function admin_page() {
		// 管理画面表示時のエラーハンドリング.
		try {
			$is_wpcli_available = $this->is_wpcli_available();
		} catch ( Exception $e ) {
			$is_wpcli_available = false;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'WP-CLI Plugin Error: ' . $e->getMessage() );
		}
		?>
		<div class="wrap">
			<h1>WP-CLI Dashboard</h1>
			<div class="card">
				<h2>WP-CLIコマンドを実行</h2>
				<?php if ( $is_wpcli_available ) : ?>
				<div class="notice notice-success">
					<p>✅ WP-CLIが利用可能です</p>
				</div>
				<?php else : ?>
				<div class="notice notice-warning">
					<p>⚠️ WP-CLI pharファイルが見つかりません。</p>
					<p>
						<button type="button" id="download-wpcli-btn" class="button button-secondary">
							WP-CLI pharファイルをダウンロード
						</button>
						<span id="download-loading" style="display:none;">ダウンロード中...</span>
					</p>
					<p><small>このプラグインはpharファイル版のWP-CLIのみを使用します。</small></p>
				</div>
				<?php endif; ?>

				<?php if ( $this->is_playground_environment() ) : ?>
				<div class="notice notice-warning">
					<p>WordPress Playground環境で実行しています。この環境はSQLiteで動作しているため、db コマンド（db export、db optimize など）は使用できません。</p>
				</div>
				<?php endif; ?>

				<div id="terminal-container">
					<div id="terminal-output"></div>
					<div id="terminal-input-line">
						<span id="terminal-prompt">wp&gt; </span>
						<input type="text"
								id="terminal-input"
								autocomplete="off"
								placeholder="WP-CLIコマンドを入力してください (例: option list)" />
						<span id="terminal-cursor">_</span>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * AJAX handler: execute a WP-CLI command.
	 */
	public function execute_wpcli_command() {
		// 基本的なセキュリティチェック.
		if ( ! current_user_can( $this->get_required_capability() ) ) {
			wp_send_json_error( '権限がありません。' );
			return;
		}

		$nonce = isset( $_POST['nonce'] ) ? wp_unslash( $_POST['nonce'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! wp_verify_nonce( $nonce, 'wpcli_nonce' ) ) {
			wp_send_json_error( 'セキュリティチェックに失敗しました。' );
			return;
		}

		$command = isset( $_POST['command'] ) ? sanitize_text_field( wp_unslash( $_POST['command'] ) ) : '';

		if ( empty( $command ) ) {
			wp_send_json_error( 'コマンドが空です。' );
		}

		// 先頭の "wp " は付けても付けなくても良い.
		$command = trim( preg_replace( '/^wp\s+/i', '', $command ) );

		$denied_reason = $this->get_denied_command_reason( $command );
		if ( $denied_reason ) {
			wp_send_json_error( $denied_reason );
		}

		// WordPress Playground など shell 実行不可の環境では、
		// ワンタイムトークンを発行してインプロセスランナー（wpcli-runner.php）に委譲する.
		if ( $this->is_playground_environment() ) {
			// Playground は SQLite で動作しており、db コマンドは mysqldump 等に依存するため実行できない.
			if ( preg_match( '/^db(\s|$)/', $command ) ) {
				wp_send_json_error( 'WordPress Playground環境ではdbコマンドは使用できません。この環境はSQLiteで動作しているため、mysqldump等に依存するdbコマンド（db export、db optimizeなど）は実行できません。' );
			}

			$phar_path = $this->find_wpcli_phar();
			if ( ! $phar_path ) {
				wp_send_json_error( 'WP-CLI pharファイルが見つかりません。「WP-CLI pharファイルをダウンロード」ボタンをクリックしてwp-cli.pharをダウンロードしてください。' );
			}

			$token = $this->create_runner_token( $command, $phar_path );
			if ( ! $token ) {
				wp_send_json_error( '実行用ワンタイムトークンの発行に失敗しました。' );
			}

			wp_send_json_success(
				array(
					'command'      => $command,
					'runner_url'   => plugins_url( 'wpcli-runner.php', __FILE__ ),
					'runner_token' => $token,
				)
			);
		}

		// db export コマンドの安全な処理.
		$command = $this->process_db_export_command( $command );

		// WP-CLI クラスが利用可能な場合は直接実行.
		if ( class_exists( 'WP_CLI' ) ) {
			try {
				ob_start();
				$result = WP_CLI::runcommand(
					$command,
					array(
						'return' => 'all',
						'parse'  => 'json',
					)
				);
				$output = ob_get_clean();

				if ( isset( $result->stdout ) ) {
					$output .= $result->stdout;
				}
				if ( isset( $result->stderr ) ) {
					$output .= $result->stderr;
				}

				wp_send_json_success( array( 'output' => $output ) );
			} catch ( Exception $e ) {
				wp_send_json_error( 'WP-CLIコマンドの実行中にエラーが発生しました: ' . $e->getMessage() );
			}
		}

		// コマンドライン版の WP-CLI を実行.
		$wp_cli = $this->get_wpcli_path();
		if ( ! $wp_cli ) {
			wp_send_json_error( 'WP-CLI pharファイルが見つかりません。「WP-CLI pharファイルをダウンロード」ボタンをクリックしてwp-cli.pharをダウンロードしてください。' );
		}

		// コマンドを個別の引数として分割.
		$command_parts   = explode( ' ', $command );
		$escaped_parts   = array_map( 'escapeshellarg', $command_parts );
		$escaped_command = implode( ' ', $escaped_parts );

		// 環境変数を設定してコマンド実行.
		$env_vars = '';
		if ( function_exists( 'putenv' ) ) {
			$env_vars = 'COLUMNS=120 ';
		}

		// DB_HOST=localhost の場合、PHP CLI のデフォルトソケットが Local WP のソケットと
		// 異なるため mysqli.default_socket を -d オプションで上書きする.
		$php_ini_args = '';
		if ( ! defined( 'DB_HOST' ) || 'localhost' === DB_HOST ) {
			$socket = $this->get_db_socket();
			if ( $socket ) {
				$php_ini_args = ' -d ' . escapeshellarg( 'mysqli.default_socket=' . $socket );
			}
		}

		$full_command = $env_vars . $wp_cli['php'] . $php_ini_args . ' ' . $wp_cli['phar']
			. ' ' . $escaped_command
			. ' --path=' . escapeshellarg( ABSPATH )
			. ' --no-color 2>&1';

		// コマンド実行時のタイムアウト設定.
		$old_time_limit = (int) ini_get( 'max_execution_time' );
		if ( $old_time_limit < 300 ) {
			set_time_limit( 300 );
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
		$output = shell_exec( $full_command );

		// タイムアウトを元に戻す.
		if ( $old_time_limit < 300 ) {
			set_time_limit( $old_time_limit );
		}

		if ( null === $output ) {
			wp_send_json_error( 'コマンドの実行に失敗しました。サーバーの設定でshell_exec()が無効になっているか、PHPの実行時間制限に達した可能性があります。' );
		}

		// 空の出力の場合のハンドリング.
		if ( '' === trim( $output ) ) {
			$output = '(コマンドが実行されましたが、出力はありませんでした)';
		}

		// レスポンスデータを組み立てる.
		$response_data = array(
			'command'      => $command,
			'full_command' => $full_command,
			'wp_cli_path'  => $wp_cli['phar'],
			'abspath'      => ABSPATH,
			'output'       => $output,
		);

		// db export コマンドの場合のみ追加情報.
		if ( false !== strpos( $command, 'db export' ) ) {
			$upload_dir = wp_upload_dir();
			$export_dir = $upload_dir['basedir'] . '/wp-cli-plugin-export';

			$response_data['export_dir']          = $export_dir;
			$response_data['export_dir_exists']   = file_exists( $export_dir );
			$response_data['export_dir_writable'] = is_writable( $export_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable

			// 作成されたファイルがあるかチェック.
			if ( file_exists( $export_dir ) ) {
				$files                         = scandir( $export_dir );
				$response_data['export_files'] = array_diff( $files, array( '.', '..' ) );
			}
		}

		wp_send_json_success( $response_data );
	}

	/**
	 * AJAX handler: download wp-cli.phar.
	 */
	public function download_wpcli_phar() {
		// 基本的なセキュリティチェック.
		if ( ! current_user_can( $this->get_required_capability() ) ) {
			wp_send_json_error( '権限がありません。' );
			return;
		}

		$nonce = isset( $_POST['nonce'] ) ? wp_unslash( $_POST['nonce'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! wp_verify_nonce( $nonce, 'wpcli_nonce' ) ) {
			wp_send_json_error( 'セキュリティチェックに失敗しました。' );
			return;
		}

		$plugin_dir = plugin_dir_path( __FILE__ );
		$phar_path  = $plugin_dir . 'wp-cli.phar';

		// 既にファイルが存在する場合は削除.
		if ( file_exists( $phar_path ) ) {
			if ( ! wp_delete_file( $phar_path ) ) {
				wp_send_json_error( '既存のファイルを削除できませんでした。ファイルの権限を確認してください。' );
			}
		}

		// ディレクトリが書き込み可能かチェック.
		if ( ! is_writable( $plugin_dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
			wp_send_json_error( 'プラグインディレクトリに書き込み権限がありません: ' . $plugin_dir );
		}

		// WP-CLI phar ファイルをダウンロード.
		$download_url = 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar';

		$response = wp_remote_get(
			$download_url,
			array(
				'timeout'    => 120,
				'user-agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . get_bloginfo( 'url' ),
				'headers'    => array(
					'Accept' => 'application/octet-stream',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$error_msg  = $response->get_error_message();
			$error_code = $response->get_error_code();

			// 具体的なエラーメッセージを提供.
			if ( false !== strpos( $error_code, 'http_request_failed' ) ) {
				$error_msg .= ' ネットワーク接続を確認してください。wp-envのローカル環境では外部接続が制限されている可能性があります。';
			}

			wp_send_json_error( 'ダウンロードに失敗しました: ' . $error_msg );
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $response_code ) {
			$response_message = wp_remote_retrieve_response_message( $response );
			wp_send_json_error( 'ダウンロードに失敗しました。HTTPステータス: ' . $response_code . ' (' . $response_message . ')' );
		}

		$file_content = wp_remote_retrieve_body( $response );
		if ( empty( $file_content ) ) {
			wp_send_json_error( 'ダウンロードしたファイルが空です。サーバーの応答を確認してください。' );
		}

		if ( strlen( $file_content ) < 500000 ) { // 500KB 未満は異常.
			wp_send_json_error( 'ダウンロードしたファイルのサイズが小さすぎます (' . number_format( strlen( $file_content ) ) . ' bytes)。' );
		}

		// 公式に公開されている SHA-512 と照合し、改ざんされた phar を実行しないようにする.
		$checksum_response = wp_remote_get( $download_url . '.sha512', array( 'timeout' => 30 ) );
		if ( is_wp_error( $checksum_response ) || 200 !== wp_remote_retrieve_response_code( $checksum_response ) ) {
			wp_send_json_error( 'WP-CLI のチェックサム（wp-cli.phar.sha512）を取得できなかったため、ダウンロードを中止しました。' );
		}
		$expected_hash = strtolower( substr( trim( wp_remote_retrieve_body( $checksum_response ) ), 0, 128 ) );
		if ( ! preg_match( '/^[a-f0-9]{128}$/', $expected_hash ) || ! hash_equals( $expected_hash, hash( 'sha512', $file_content ) ) ) {
			wp_send_json_error( 'ダウンロードした WP-CLI のチェックサムが一致しません。通信が改ざんされている可能性があるため保存しませんでした。' );
		}

		// ファイルを保存.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$result = file_put_contents( $phar_path, $file_content, LOCK_EX );
		if ( false === $result ) {
			$error_msg = 'ファイルの保存に失敗しました。';
			if ( ! is_writable( dirname( $phar_path ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
				$error_msg .= ' ディレクトリに書き込み権限がありません。';
			}
			if ( disk_free_space( dirname( $phar_path ) ) < strlen( $file_content ) ) {
				$error_msg .= ' ディスク容量が不足しています。';
			}
			wp_send_json_error( $error_msg );
		}

		// ファイルの実行権限を設定（失敗してもダウンロードは続行）.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		chmod( $phar_path, 0755 );

		// ダウンロードしたファイルが正常な Phar ファイルかチェック.
		if ( ! $this->is_valid_phar_file( $phar_path ) ) {
			wp_delete_file( $phar_path );
			wp_send_json_error( 'ダウンロードしたファイルは正常なPharファイルではありません。' );
		}

		// WP-CLI ファイルの基本的な検証（ファイルサイズ）.
		$file_size = filesize( $phar_path );
		if ( $file_size < 1000000 ) { // 1MB 未満は異常.
			wp_delete_file( $phar_path );
			wp_send_json_error( 'ダウンロードしたファイルのサイズが異常です。' );
		}

		wp_send_json_success( 'WP-CLIのダウンロードが完了しました。' );
	}

	/**
	 * Check whether WP-CLI is available.
	 *
	 * @return bool
	 */
	private function is_wpcli_available() {
		// WP-CLI クラスが利用可能かチェック.
		if ( class_exists( 'WP_CLI' ) ) {
			return true;
		}

		// phar ファイルの存在をチェック（shell 実行不可の環境でも判定できるようにする）.
		if ( $this->find_wpcli_phar() ) {
			return true;
		}

		return false;
	}

	/**
	 * Return candidate paths for the wp-cli.phar file.
	 *
	 * @return string[]
	 */
	private function get_phar_candidate_paths() {
		// phar ファイルのみを使用する（サーバーインストール版は使わない）.
		return array(
			plugin_dir_path( __FILE__ ) . 'wp-cli.phar', // プラグインディレクトリ内（最優先）.
			ABSPATH . 'wp-cli.phar',                     // WordPress ルート.
			dirname( ABSPATH ) . '/wp-cli.phar',         // WordPress の親ディレクトリ.
			( isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '' ) . '/wp-cli.phar',  // ドキュメントルート.
			getcwd() . '/wp-cli.phar',                   // 現在のディレクトリ.
		);
	}

	/**
	 * Find a readable and valid wp-cli.phar without relying on shell access.
	 *
	 * @return string|false Raw phar path, or false if not found.
	 */
	private function find_wpcli_phar() {
		foreach ( $this->get_phar_candidate_paths() as $phar_path ) {
			if ( file_exists( $phar_path ) && is_readable( $phar_path ) && $this->is_valid_phar_file( $phar_path ) ) {
				return $phar_path;
			}
		}
		return false;
	}

	/**
	 * Check whether shell_exec() actually works in this environment.
	 *
	 * WordPress Playground (PHP WASM) では shell_exec は定義されているが
	 * 常に null を返すため、function_exists だけでは判定できない.
	 *
	 * @return bool
	 */
	private function is_shell_exec_working() {
		static $works = null;
		if ( null !== $works ) {
			return $works;
		}

		if ( ! function_exists( 'shell_exec' ) ) {
			$works = false;
			return $works;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
		$output = @shell_exec( 'echo dashboard_wpcli_shell_test' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- disable_functions 環境では warning が出るため抑制する.
		$works  = is_string( $output ) && false !== strpos( $output, 'dashboard_wpcli_shell_test' );

		return $works;
	}

	/**
	 * Check whether the current request is running in a shell-less environment
	 * such as WordPress Playground (PHP WASM), where the in-process runner
	 * (wpcli-runner.php) is used instead of shell_exec().
	 *
	 * @return bool
	 */
	private function is_playground_environment() {
		return 'cli' === PHP_SAPI && ! $this->is_shell_exec_working();
	}

	/**
	 * Return why a WP-CLI command must not run from the dashboard, or '' when it may.
	 *
	 * 引数は escapeshellarg で個別にエスケープされるためシェルインジェクションは起きないが、
	 * WP-CLI 自体に PHP を実行するコマンド（eval 等）やグローバル引数（--exec / --require）があり、
	 * 管理画面経由の任意コード実行やファイル改変制限（DISALLOW_FILE_MODS）の迂回につながるため拒否する.
	 *
	 * @param string $command Command without the leading "wp".
	 * @return string Reason for refusal, or '' if allowed.
	 */
	private function get_denied_command_reason( $command ) {
		// シェルのメタ文字は不要なので一律拒否する（多重防御）.
		if ( preg_match( '/[;&|<>`$\\\\]/', $command ) ) {
			return 'シェルのメタ文字（; & | < > ` $ \\）を含むコマンドは実行できません。';
		}

		$tokens = preg_split( '/\s+/', strtolower( trim( $command ) ) );
		$top    = isset( $tokens[0] ) ? $tokens[0] : '';
		$sub    = isset( $tokens[1] ) ? $tokens[1] : '';

		// PHP コードを実行できるグローバル引数・リモート実行の引数.
		foreach ( $tokens as $token ) {
			if ( preg_match( '/^--(exec|require|ssh|http|path)(=|$)/', $token ) ) {
				return '引数 ' . strtok( $token, '=' ) . ' はダッシュボードからは使用できません。';
			}
		}

		/**
		 * Filters the WP-CLI top-level commands that the dashboard refuses to run.
		 *
		 * @param string[] $denied Top-level command names.
		 */
		// 任意のパスにファイルを書き出す引数を拒否する.
		// 例: wp search-replace --export=wp-content/x.php は DB の内容（投稿本文の PHP コード等）を
		// そのまま .php として書き出せるため、eval 拒否や DISALLOW_FILE_MODS の迂回につながる.
		// --export（値なし）は STDOUT への出力なので許可する.
		foreach ( $tokens as $token ) {
			if ( preg_match( '/^--(export=|log=|dir(=|$)|filename_format(=|$)|result-file(=|$)|tee(=|$))/', $token ) ) {
				return '引数 ' . strtok( $token, '=' ) . ' （任意パスへのファイル書き出し）はダッシュボードからは使用できません。';
			}
		}

		$denied_top = (array) apply_filters(
			'dashboard_wpcli_denied_commands',
			array( 'eval', 'eval-file', 'shell', 'package', 'cli', 'server' )
		);
		if ( in_array( $top, $denied_top, true ) ) {
			return 'wp ' . $top . ' はダッシュボードからは実行できません（PHP コードの実行やサーバー環境の変更につながるため）。';
		}

		// サイトがファイル変更を禁止している場合は、プラグイン・テーマ・コア・設定ファイルの変更も拒否する.
		if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			$file_mods = array(
				'plugin'   => array( 'install', 'update', 'delete', 'uninstall' ),
				'theme'    => array( 'install', 'update', 'delete' ),
				'core'     => array( 'download', 'update', 'install', 'multisite-install' ),
				'language' => array( 'core', 'plugin', 'theme' ),
				'config'   => array( 'set', 'delete', 'create', 'shuffle-salts', 'edit' ),
			);
			// サブコマンドを問わずファイルを生成するコマンド.
			if ( in_array( $top, array( 'scaffold', 'i18n', 'dist-archive' ), true ) ) {
				return 'このサイトでは DISALLOW_FILE_MODS が有効なため、wp ' . $top . ' は実行できません。';
			}
			if ( isset( $file_mods[ $top ] ) && in_array( $sub, $file_mods[ $top ], true ) ) {
				return 'このサイトでは DISALLOW_FILE_MODS が有効なため、wp ' . $top . ' ' . $sub . ' は実行できません。';
			}
		}

		return '';
	}

	/**
	 * Create a one-time token file for the in-process runner (wpcli-runner.php).
	 *
	 * ランナーは WordPress をロードせずに直接アクセスされるため、
	 * 認証済みのこのコンテキストで実行内容（argv）を確定させて
	 * 一時ファイルに保存し、トークンだけをクライアントに返す.
	 *
	 * @param string $command   Sanitized WP-CLI command (without leading "wp").
	 * @param string $phar_path Path to wp-cli.phar.
	 * @return string|false Token on success, false on failure.
	 */
	private function create_runner_token( $command, $phar_path ) {
		try {
			$token = bin2hex( random_bytes( 32 ) );
		} catch ( Exception $e ) {
			return false;
		}

		$argv = array_merge(
			array( 'wp' ),
			array_values( array_filter( explode( ' ', $command ), 'strlen' ) ),
			array( '--path=' . ABSPATH, '--no-color' )
		);

		$payload = array(
			'argv'    => $argv,
			'phar'    => $phar_path,
			'created' => time(),
		);

		$token_file = sys_get_temp_dir() . '/dashboard-wpcli-' . $token . '.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$written = file_put_contents( $token_file, wp_json_encode( $payload ) );

		return ( false === $written ) ? false : $token;
	}

	/**
	 * Return WP-CLI PHP binary and phar path.
	 *
	 * @return array|false Array with 'php' and 'phar' keys (shell-escaped), or false if not found.
	 */
	private function get_wpcli_path() {
		// PHP 実行可能パスを取得.
		$php_binary = $this->get_php_binary();

		$phar_paths = $this->get_phar_candidate_paths();

		$escaped_php = escapeshellarg( $php_binary );

		foreach ( $phar_paths as $phar_path ) {
			if ( file_exists( $phar_path ) && is_readable( $phar_path ) ) {
				$test_command = $escaped_php . ' ' . escapeshellarg( $phar_path ) . ' --version 2>/dev/null';
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
				$output  = shell_exec( $test_command );
				$phar_ok = ( $output && false !== strpos( $output, 'WP-CLI' ) )
					|| $this->is_valid_phar_file( $phar_path );
				if ( $phar_ok ) {
					return array(
						'php'  => $escaped_php,
						'phar' => escapeshellarg( $phar_path ),
					);
				}
			}
		}

		return false;
	}

	/**
	 * Return the Unix socket path used by the current DB connection, or empty string if none.
	 *
	 * @return string
	 */
	private function get_db_socket() {
		global $wpdb;
		$row = $wpdb->get_row( "SHOW VARIABLES LIKE 'socket'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL returns column name "Value" with capital V.
		if ( $row && ! empty( $row->Value ) && file_exists( $row->Value ) ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			return $row->Value;
		}
		return '';
	}

	/**
	 * Detect the PHP CLI binary path.
	 *
	 * @return string
	 */
	private function get_php_binary() {
		// PHP_BINARY が php-fpm の場合は CLI バイナリを探す（Local WP 対応）.
		// Local WP では php-fpm は .../sbin/php-fpm、CLI は .../bin/php に存在する.
		// shell_exec が制限されている環境でも is_executable() で直接確認する.
		if ( defined( 'PHP_BINARY' ) && ! empty( PHP_BINARY ) ) {
			$php_bin = PHP_BINARY;
			if ( 'php-fpm' === basename( $php_bin ) ) {
				$sbin_dir      = dirname( $php_bin );
				$base_dir      = dirname( $sbin_dir );
				$cli_candidate = $base_dir . '/bin/php';
				if ( is_executable( $cli_candidate ) ) {
					return $cli_candidate;
				}
			} elseif ( is_executable( $php_bin ) && false === strpos( $php_bin, 'php-fpm' ) ) {
				return $php_bin;
			}
		}

		// 一般的な PHP CLI パス.
		$php_paths = array(
			'/usr/bin/php',
			'/usr/local/bin/php',
			'/opt/alt/php74/usr/bin/php',
			'/opt/alt/php80/usr/bin/php',
			'/opt/alt/php81/usr/bin/php',
			'/opt/alt/php82/usr/bin/php',
			'php',
		);

		foreach ( $php_paths as $php_path ) {
			if ( ! empty( $php_path ) ) {
				$test_command = escapeshellarg( $php_path ) . ' --version 2>/dev/null';
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
				$output = shell_exec( $test_command );
				if ( $output && false !== strpos( $output, 'PHP' ) && false === strpos( $output, 'php-fpm' ) ) {
					return $php_path;
				}
			}
		}

		return 'php';
	}

	/**
	 * Validate that a file is a legitimate WP-CLI phar.
	 *
	 * @param string $file_path Path to the file.
	 * @return bool
	 */
	private function is_valid_phar_file( $file_path ) {
		if ( ! file_exists( $file_path ) ) {
			return false;
		}

		// Phar ファイルのマジックナンバーをチェック.
		$handle = fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return false;
		}

		$magic = fread( $handle, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		// WP-CLI phar ファイルは shebang または PHP タグで始まる.
		$is_shebang = '#!' === substr( $magic, 0, 2 );
		$is_php_tag = '<?' === substr( $magic, 0, 2 );
		$is_zip     = "\x50\x4b\x03\x04" === substr( $magic, 0, 4 );

		if ( ! $is_shebang && ! $is_php_tag && ! $is_zip ) {
			return false;
		}

		// ファイル内容に "WP-CLI" 文字列が含まれているかチェック（簡易的な検証）.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$content_sample = file_get_contents( $file_path, false, null, 0, 10000 );
		if ( false === strpos( $content_sample, 'WP-CLI' ) && false === strpos( $content_sample, 'wp-cli' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Rewrite db export command to use a safe output directory.
	 *
	 * @param string $command The original command string.
	 * @return string
	 */
	private function process_db_export_command( $command ) {
		// db export コマンドかチェック.
		if ( ! preg_match( '/^db\s+export/', $command ) ) {
			return $command;
		}

		// 安全なエクスポートディレクトリを作成.
		$export_dir = $this->get_secure_export_directory();
		if ( ! $export_dir ) {
			wp_send_json_error( 'エクスポート用ディレクトリの作成に失敗しました。' );
		}

		// ディレクトリの存在と書き込み権限を再確認.
		if ( ! file_exists( $export_dir ) ) {
			if ( ! wp_mkdir_p( $export_dir ) ) {
				wp_send_json_error( 'エクスポートディレクトリの作成に失敗しました: ' . $export_dir );
			}
		}

		if ( ! is_writable( $export_dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
			wp_send_json_error( 'エクスポートディレクトリに書き込み権限がありません: ' . $export_dir );
		}

		// ファイル名を生成（タイムスタンプ付き）.
		// URL を推測されないよう、タイムスタンプに加えてランダム文字列を付ける.
		$timestamp   = gmdate( 'Y-m-d_H-i-s' );
		$filename    = 'database_export_' . $timestamp . '_' . wp_generate_password( 32, false ) . '.sql';
		$export_path = $export_dir . '/' . $filename;

		// パスの正規化（ダブルスラッシュなどを修正）.
		$export_path = str_replace( '//', '/', $export_path );

		// コマンドにファイルパスが指定されていない場合は追加.
		if ( ! preg_match( '/\s+[^\s]+\.sql(\s|$)/', $command ) ) {
			$command .= ' ' . escapeshellarg( $export_path );
		} else {
			// 既存のパスを安全なパスに置換.
			$command = preg_replace( '/(\s+)([^\s]+\.sql)(\s|$)/', '$1' . escapeshellarg( $export_path ) . '$3', $command );
		}

		return $command;
	}

	/**
	 * Create and return a secure directory for db export files.
	 *
	 * @return string|false Directory path, or false on failure.
	 */
	private function get_secure_export_directory() {
		// wp-uploads ディレクトリ内にエクスポート用ディレクトリを作成.
		$upload_dir = wp_upload_dir();
		$export_dir = $upload_dir['basedir'] . '/wp-cli-plugin-export';

		// パスの正規化.
		$export_dir = str_replace( '\\', '/', $export_dir );
		$export_dir = rtrim( $export_dir, '/' );

		// ディレクトリが存在しない場合は作成.
		if ( ! file_exists( $export_dir ) ) {
			// 権限を明示的に設定してディレクトリ作成.
			if ( ! wp_mkdir_p( $export_dir ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'WP-CLI Plugin: Failed to create export directory: ' . $export_dir );
				return false;
			}

			// ディレクトリの権限を設定.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			chmod( $export_dir, 0755 );
		}

		// 既存ディレクトリも含め、毎回保護ファイルを最新の内容にする.
		$this->protect_export_directory( $export_dir );

		// ディレクトリが書き込み可能かチェック.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
		if ( ! is_writable( $export_dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			chmod( $export_dir, 0755 );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
			if ( ! is_writable( $export_dir ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'WP-CLI Plugin: Export directory is not writable: ' . $export_dir );
				return false;
			}
		}

		return $export_dir;
	}

	/**
	 * Write deny rules and an empty index.php into the export directory.
	 *
	 * Apache 2.4 (mod_authz_core) と 2.2 の両方で全アクセスを拒否する.
	 * nginx 等 .htaccess を解釈しない環境では、推測できないファイル名と画面離脱時の削除で守る.
	 *
	 * @param string $export_dir Directory path.
	 * @return void
	 */
	private function protect_export_directory( $export_dir ) {
		$htaccess_content  = "Options -Indexes\n";
		$htaccess_content .= "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n";
		$htaccess_content .= "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $export_dir . '/.htaccess', $htaccess_content ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'WP-CLI Plugin: Failed to create .htaccess file in: ' . $export_dir );
		}

		if ( ! file_exists( $export_dir . '/index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $export_dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * AJAX handler: delete the exports directory.
	 */
	public function cleanup_exports_directory() {
		// セキュリティチェック.
		if ( ! current_user_can( $this->get_required_capability() ) ) {
			wp_send_json_error( '権限がありません。' );
			return;
		}

		$nonce = isset( $_POST['nonce'] ) ? wp_unslash( $_POST['nonce'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! wp_verify_nonce( $nonce, 'wpcli_cleanup_nonce' ) ) {
			wp_send_json_error( 'セキュリティチェックに失敗しました。' );
			return;
		}

		$upload_dir = wp_upload_dir();
		$export_dir = $upload_dir['basedir'] . '/wp-cli-plugin-export';

		if ( file_exists( $export_dir ) ) {
			$this->recursive_remove_directory( $export_dir );
			wp_send_json_success( 'エクスポートディレクトリを削除しました。' );
		} else {
			wp_send_json_success( 'エクスポートディレクトリは存在しません。' );
		}
	}

	/**
	 * On admin page change, clean up the exports directory.
	 */
	public function cleanup_on_page_change() {
		// エクスポートディレクトリは管理者間で共有のため、権限のないユーザーの画面遷移では操作しない.
		if ( ! current_user_can( $this->get_required_capability() ) ) {
			return;
		}

		// 現在のページがプラグインページでない場合、exports フォルダを削除.
		$current_page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( is_admin() && 'dashboard-wpcli' !== $current_page ) {
			// セッションでプラグインページにアクセスしていたかチェック.
			if ( isset( $_SESSION['wpcli_accessed'] ) || get_transient( 'wpcli_page_accessed_' . get_current_user_id() ) ) {
				$upload_dir = wp_upload_dir();
				$export_dir = $upload_dir['basedir'] . '/wp-cli-plugin-export';

				if ( file_exists( $export_dir ) ) {
					$this->recursive_remove_directory( $export_dir );
				}

				// セッション/トランジェントをクリア.
				unset( $_SESSION['wpcli_accessed'] );
				delete_transient( 'wpcli_page_accessed_' . get_current_user_id() );
			}
		} elseif ( 'dashboard-wpcli' === $current_page ) {
			// プラグインページにアクセス中であることを記録.
			set_transient( 'wpcli_page_accessed_' . get_current_user_id(), true, HOUR_IN_SECONDS );
		}
	}

	/**
	 * Recursively remove a directory and its contents.
	 *
	 * @param string $dir Directory path.
	 * @return bool
	 */
	private function recursive_remove_directory( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return false;
		}

		$files = array_diff( scandir( $dir ), array( '.', '..' ) );
		foreach ( $files as $file ) {
			$path = $dir . '/' . $file;
			if ( is_dir( $path ) ) {
				$this->recursive_remove_directory( $path );
			} else {
				wp_delete_file( $path );
			}
		}

		return rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}

// プラグインの初期化（エラーハンドリング付き）.
try {
	new DashboardWPCLI();
} catch ( Exception $e ) {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	error_log( 'WP-CLI Plugin Initialization Error: ' . $e->getMessage() );
	// 致命的なエラーの場合でも管理画面を表示できるように.
	if ( is_admin() ) {
		add_action(
			'admin_notices',
			function () use ( $e ) {
				echo '<div class="notice notice-error"><p>WP-CLI Plugin Error: ' . esc_html( $e->getMessage() ) . '</p></div>';
			}
		);
	}
}
