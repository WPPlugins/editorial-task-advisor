<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes only the SEO fields MARR explicitly owns for the current workflow.
 * Existing-article rewrites update the meta description only; new drafts may
 * store an SEO title plus meta description. Social-image fields stay read-only
 * so separately configured OGP/Twitter images are never replaced.
 */
final class SEO {
	const SSP_TITLE_KEY         = 'ssp_meta_title';
	const SSP_DESCRIPTION_KEY   = 'ssp_meta_description';
	const SSP_CANONICAL_KEY     = 'ssp_meta_canonical';
	const SSP_SOCIAL_IMAGE_KEY  = 'ssp_meta_image';
	const YOAST_DESCRIPTION_KEY = '_yoast_wpseo_metadesc';
	const YOAST_TITLE_KEY       = '_yoast_wpseo_title';
	const YOAST_CANONICAL_KEY   = '_yoast_wpseo_canonical';
	const CORE_TITLE_KEY        = '_marr_seo_title';
	const CORE_DESCRIPTION_KEY  = '_marr_meta_description';
	const CORE_CANONICAL_KEY    = '_marr_canonical_mode';

	/**
	 * Read-only inventory used by the Connections UI. Detection is broader than
	 * write support so MARR can report an installed SEO plugin without pretending
	 * that it can safely write that plugin's private metadata format.
	 */
	public static function inventory() {
		$rows = array(
			array( 'id'=>'seo_simple_pack', 'label'=>'SEO SIMPLE PACK', 'slug'=>'seo-simple-pack', 'write_supported'=>true, 'runtime'=> class_exists( '\\SSP_MetaBox' ) || defined( 'SSP_VERSION' ) || defined( 'SEO_SIMPLE_PACK_VERSION' ) ),
			array( 'id'=>'yoast_seo', 'label'=>'Yoast SEO', 'slug'=>'wordpress-seo', 'write_supported'=>true, 'runtime'=> defined( 'WPSEO_VERSION' ) ),
			array( 'id'=>'aioseo', 'label'=>'All in One SEO', 'slug'=>'all-in-one-seo-pack', 'write_supported'=>false, 'runtime'=> defined( 'AIOSEO_VERSION' ) || class_exists( '\\AIOSEO\\Plugin\\Common\\Main' ) ),
			array( 'id'=>'rank_math', 'label'=>'Rank Math SEO', 'slug'=>'seo-by-rank-math', 'write_supported'=>false, 'runtime'=> defined( 'RANK_MATH_VERSION' ) || class_exists( '\\RankMath\\Helper' ) ),
			array( 'id'=>'seopress', 'label'=>'SEOPress', 'slug'=>'wp-seopress', 'write_supported'=>false, 'runtime'=> defined( 'SEOPRESS_VERSION' ) || function_exists( 'seopress_init' ) ),
			array( 'id'=>'the_seo_framework', 'label'=>'The SEO Framework', 'slug'=>'autodescription', 'write_supported'=>false, 'runtime'=> defined( 'THE_SEO_FRAMEWORK_VERSION' ) || function_exists( 'the_seo_framework' ) ),
		);
		$out = array();
		foreach ( $rows as $row ) {
			$file = self::active_plugin_file_by_slug( (string) $row['slug'] );
			$active = ! empty( $row['runtime'] ) || '' !== $file;
			$version = '';
			if ( 'seo_simple_pack' === $row['id'] ) {
				$version = defined( 'SSP_VERSION' ) ? (string) SSP_VERSION : ( defined( 'SEO_SIMPLE_PACK_VERSION' ) ? (string) SEO_SIMPLE_PACK_VERSION : '' );
			} elseif ( 'yoast_seo' === $row['id'] && defined( 'WPSEO_VERSION' ) ) {
				$version = (string) WPSEO_VERSION;
			} elseif ( 'aioseo' === $row['id'] && defined( 'AIOSEO_VERSION' ) ) {
				$version = (string) AIOSEO_VERSION;
			} elseif ( 'rank_math' === $row['id'] && defined( 'RANK_MATH_VERSION' ) ) {
				$version = (string) RANK_MATH_VERSION;
			} elseif ( 'seopress' === $row['id'] && defined( 'SEOPRESS_VERSION' ) ) {
				$version = (string) SEOPRESS_VERSION;
			} elseif ( 'the_seo_framework' === $row['id'] && defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
				$version = (string) THE_SEO_FRAMEWORK_VERSION;
			}
			if ( '' === $version && '' !== $file ) { $version = self::plugin_header_version( $file ); }
			$out[] = array(
				'id' => (string) $row['id'],
				'label' => (string) $row['label'],
				'slug' => (string) $row['slug'],
				'active' => $active,
				'write_supported' => ! empty( $row['write_supported'] ),
				'plugin_file' => $file,
				'version' => $version,
			);
		}
		return $out;
	}

	public static function provider() {
		$providers = self::detected_providers();
		if ( count( $providers ) > 1 ) {
			return 'conflict';
		}
		return empty( $providers ) ? 'none' : $providers[0];
	}

	public static function is_supported() {
		return in_array( self::provider(), array( 'seo_simple_pack', 'yoast_seo' ), true );
	}

	public static function label() {
		switch ( self::provider() ) {
			case 'seo_simple_pack':
				return 'SEO SIMPLE PACK';
			case 'yoast_seo':
				return 'Yoast SEO';
			case 'conflict':
				return 'SEOプラグイン競合';
			default:
				return '未検出';
		}
	}

	public static function version() {
		if ( self::provider() === 'seo_simple_pack' ) {
			if ( defined( 'SSP_VERSION' ) ) {
				return (string) SSP_VERSION;
			}
			if ( defined( 'SEO_SIMPLE_PACK_VERSION' ) ) {
				return (string) SEO_SIMPLE_PACK_VERSION;
			}
			return self::plugin_header_version( 'seo-simple-pack/seo-simple-pack.php' );
		}
		if ( self::provider() === 'yoast_seo' ) {
			return defined( 'WPSEO_VERSION' ) ? (string) WPSEO_VERSION : self::plugin_header_version( 'wordpress-seo/wp-seo.php' );
		}
		return '';
	}

	public static function status_detail() {
		$provider = self::provider();
		if ( $provider === 'conflict' ) {
			return 'SEO SIMPLE PACKとYoast SEOを同時検出しました。SEO出力の重複を解消してください。';
		}
		if ( $provider === 'none' ) {
			return 'SEO SIMPLE PACKまたはYoast SEOが必要です。';
		}
		$version = self::version();
		return self::label() . ( $version !== '' ? ' ' . $version : '（バージョン不明）' );
	}

	/**
	 * Read-only SEO contract check used before generated metadata is written.
	 */
	public static function preflight_status() {
		$provider = self::provider();
		$version  = self::version();
		$key      = self::description_key();

		if ( 'conflict' === $provider ) {
			return array( 'ok' => false, 'provider' => $provider, 'version' => '', 'description_key' => '', 'detail' => self::status_detail() );
		}
		if ( ! in_array( $provider, array( 'seo_simple_pack', 'yoast_seo' ), true ) || is_wp_error( $key ) ) {
			return array( 'ok' => false, 'provider' => $provider, 'version' => '', 'description_key' => '', 'detail' => self::status_detail() );
		}
		if ( '' === trim( (string) $version ) ) {
			return array(
				'ok' => false,
				'provider' => $provider,
				'version' => '',
				'description_key' => (string) $key,
				'detail' => self::label() . 'のバージョンを確認できないため、SEOメタ情報の自動書き込みを停止します。',
			);
		}
		return array(
			'ok' => true,
			'provider' => $provider,
			'version' => (string) $version,
			'description_key' => (string) $key,
			'detail' => self::label() . ' ' . $version . ' / ' . (string) $key,
		);
	}

	public static function save_description( $post_id, $description ) {
		$key = self::description_key();
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$value = trim( (string) $description );
		update_post_meta( (int) $post_id, $key, wp_slash( $value ) );
		$stored = (string) get_post_meta( (int) $post_id, $key, true );
		if ( $stored !== $value ) {
			return new \WP_Error( 'marr_seo_description_persist', 'SEOメタディスクリプションの保存結果を読み戻し確認できません。' );
		}
		return true;
	}

	public static function read_description( $post_id ) {
		$key = self::description_key();
		return is_wp_error( $key ) ? $key : (string) get_post_meta( (int) $post_id, $key, true );
	}

	public static function new_article_preflight_status() {
		$provider = self::provider();
		if ( 'conflict' === $provider ) {
			return array( 'ok' => false, 'provider' => 'conflict', 'version' => '', 'detail' => self::status_detail() );
		}
		if ( 'none' === $provider ) {
			return array(
				'ok' => true,
				'provider' => 'wordpress_core',
				'version' => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '',
				'detail' => 'SEOプラグインなし・WordPress標準下書き＋AI編集部の非公開メタで作成可能',
			);
		}
		$version = self::version();
		if ( ! in_array( $provider, array( 'yoast_seo', 'seo_simple_pack' ), true ) || '' === trim( (string) $version ) ) {
			return array( 'ok' => false, 'provider' => $provider, 'version' => '', 'detail' => self::label() . 'の互換バージョンを確認できません。' );
		}
		return array(
			'ok' => true,
			'provider' => $provider,
			'version' => (string) $version,
			'detail' => self::label() . ' ' . (string) $version . '・新規記事メタ読戻し対応',
		);
	}

	/**
	 * Save the fields explicitly owned by Yoast for a new draft. Canonical mode
	 * "self" deliberately stores no custom canonical so Yoast derives the final
	 * public URL after the human publishes the post.
	 */
	public static function save_new_article( $post_id, $seo_title, $description, $canonical_mode = 'self' ) {
		$status = self::new_article_preflight_status();
		if ( empty( $status['ok'] ) ) {
			return new \WP_Error( 'marr_new_article_seo_provider_required', (string) $status['detail'] );
		}
		$post_id = (int) $post_id;
		$title = trim( wp_strip_all_tags( (string) $seo_title ) );
		$description = trim( wp_strip_all_tags( (string) $description ) );
		if ( $post_id < 1 || '' === $title || '' === $description || 'self' !== (string) $canonical_mode ) {
			return new \WP_Error( 'marr_new_article_seo_payload', '新規記事のSEO情報を安全に保存できる形式ではありません。' );
		}
		$provider = (string) $status['provider'];
		if ( 'yoast_seo' === $provider ) {
			update_post_meta( $post_id, self::YOAST_TITLE_KEY, wp_slash( $title ) );
			update_post_meta( $post_id, self::YOAST_DESCRIPTION_KEY, wp_slash( $description ) );
			delete_post_meta( $post_id, self::YOAST_CANONICAL_KEY );
		} elseif ( 'seo_simple_pack' === $provider ) {
			update_post_meta( $post_id, self::SSP_TITLE_KEY, wp_slash( $title ) );
			update_post_meta( $post_id, self::SSP_DESCRIPTION_KEY, wp_slash( $description ) );
			delete_post_meta( $post_id, self::SSP_CANONICAL_KEY );
		} else {
			// WordPress core has no per-post meta-description field. Preserve the
			// generated SEO copy in MARR-owned private meta while post_title/excerpt
			// remain the portable public WordPress fields.
			update_post_meta( $post_id, self::CORE_TITLE_KEY, wp_slash( $title ) );
			update_post_meta( $post_id, self::CORE_DESCRIPTION_KEY, wp_slash( $description ) );
			update_post_meta( $post_id, self::CORE_CANONICAL_KEY, 'self' );
		}
		$readback = self::read_new_article( $post_id );
		if ( is_wp_error( $readback )
			|| ! hash_equals( $title, (string) $readback['seo_title'] )
			|| ! hash_equals( $description, (string) $readback['meta_description'] )
			|| ! in_array( (string) $readback['canonical'], array( '', 'self' ), true ) ) {
			return new \WP_Error( 'marr_new_article_seo_readback', 'SEO情報を保存して読み戻し確認できません。' );
		}
		return $readback;
	}

	public static function read_new_article( $post_id ) {
		$status = self::new_article_preflight_status();
		if ( empty( $status['ok'] ) ) {
			return new \WP_Error( 'marr_new_article_seo_provider_required', (string) $status['detail'] );
		}
		$provider = (string) $status['provider'];
		if ( 'yoast_seo' === $provider ) {
			return array(
				'provider' => $provider,
				'version' => (string) $status['version'],
				'seo_title' => (string) get_post_meta( (int) $post_id, self::YOAST_TITLE_KEY, true ),
				'meta_description' => (string) get_post_meta( (int) $post_id, self::YOAST_DESCRIPTION_KEY, true ),
				'canonical' => (string) get_post_meta( (int) $post_id, self::YOAST_CANONICAL_KEY, true ),
			);
		}
		if ( 'seo_simple_pack' === $provider ) {
			return array(
				'provider' => $provider,
				'version' => (string) $status['version'],
				'seo_title' => (string) get_post_meta( (int) $post_id, self::SSP_TITLE_KEY, true ),
				'meta_description' => (string) get_post_meta( (int) $post_id, self::SSP_DESCRIPTION_KEY, true ),
				'canonical' => (string) get_post_meta( (int) $post_id, self::SSP_CANONICAL_KEY, true ),
			);
		}
		return array(
			'provider' => 'wordpress_core',
			'version' => (string) $status['version'],
			'seo_title' => (string) get_post_meta( (int) $post_id, self::CORE_TITLE_KEY, true ),
			'meta_description' => (string) get_post_meta( (int) $post_id, self::CORE_DESCRIPTION_KEY, true ),
			'canonical' => (string) get_post_meta( (int) $post_id, self::CORE_CANONICAL_KEY, true ),
		);
	}

	public static function read_public_snapshot( $post_id ) {
		$provider = self::provider();
		if ( 'conflict' === $provider ) {
			return new \WP_Error( 'marr_seo_provider_conflict', self::status_detail() );
		}
		$description = self::read_description( (int) $post_id );
		if ( is_wp_error( $description ) ) {
			return $description;
		}
		return array(
			'provider' => $provider,
			'version' => self::version(),
			'seo_title' => 'yoast_seo' === $provider ? (string) get_post_meta( (int) $post_id, self::YOAST_TITLE_KEY, true ) : '',
			'meta_description' => (string) $description,
			'canonical' => 'yoast_seo' === $provider ? (string) get_post_meta( (int) $post_id, self::YOAST_CANONICAL_KEY, true ) : '',
		);
	}

	public static function social_image_mode( $post_id ) {
		if ( self::provider() === 'seo_simple_pack' ) {
			$value = trim( (string) get_post_meta( (int) $post_id, self::SSP_SOCIAL_IMAGE_KEY, true ) );
			return $value !== '' ? 'separate_social_image_preserved' : 'featured_image_expected';
		}
		if ( self::provider() === 'yoast_seo' ) {
			$keys = array(
				'_yoast_wpseo_opengraph-image-id',
				'_yoast_wpseo_opengraph-image',
				'_yoast_wpseo_twitter-image-id',
				'_yoast_wpseo_twitter-image',
			);
			foreach ( $keys as $key ) {
				if ( trim( (string) get_post_meta( (int) $post_id, $key, true ) ) !== '' ) {
					return 'separate_social_image_preserved';
				}
			}
		}
		return 'featured_image_expected';
	}

	private static function description_key() {
		if ( self::provider() === 'seo_simple_pack' ) {
			return self::SSP_DESCRIPTION_KEY;
		}
		if ( self::provider() === 'yoast_seo' ) {
			return self::YOAST_DESCRIPTION_KEY;
		}
		return new \WP_Error( 'marr_seo_provider', self::status_detail() );
	}

	private static function detected_providers() {
		$providers = array();
		foreach ( self::inventory() as $row ) {
			if ( ! empty( $row['active'] ) && ! empty( $row['write_supported'] ) ) {
				$providers[] = (string) $row['id'];
			}
		}
		return array_values( array_unique( $providers ) );
	}

	private static function active_plugin_file_by_slug( $slug ) {
		$slug = sanitize_key( (string) $slug );
		if ( '' === $slug ) { return ''; }
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( array_unique( array_map( 'strval', $active ) ) as $plugin_file ) {
			$first = strtok( $plugin_file, '/' );
			if ( $slug === sanitize_key( (string) $first ) ) { return $plugin_file; }
		}
		return '';
	}

	private static function plugin_is_active( $plugin_file ) {
		$active = (array) get_option( 'active_plugins', array() );
		if ( in_array( $plugin_file, $active, true ) ) {
			return true;
		}
		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', array() );
			return isset( $network[ $plugin_file ] );
		}
		return false;
	}

	private static function plugin_header_version( $plugin_file ) {
		$path = trailingslashit( WP_PLUGIN_DIR ) . $plugin_file;
		if ( ! is_readable( $path ) || ! function_exists( 'get_file_data' ) ) {
			return '';
		}
		$data = get_file_data( $path, array( 'version' => 'Version' ), 'plugin' );
		return isset( $data['version'] ) ? (string) $data['version'] : '';
	}
}
