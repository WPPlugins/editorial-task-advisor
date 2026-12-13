<?php
/** Reused SDK product-scoped translations; vendor templates remain untouched. */
if (!defined('ABSPATH')) { exit; }
// Keep the SDK vendor tree untouched while making the first-run/license UI
// understandable in Japanese. Freemius exposes fs_override_i18n() for
// product-scoped inline phrase overrides; do not fork SDK templates.
if ( function_exists( 'fs_override_i18n' ) ) {
    ( static function () {
        $locale = ( function_exists( 'aedfw_effective_admin_ui_locale' ) ? (string) aedfw_effective_admin_ui_locale() : (( function_exists( 'get_user_locale' ) ? (string) get_user_locale() : (string) get_locale() )) );
        if ( 0 === strpos( $locale, 'ja' ) ) {
            fs_override_i18n( array(
                'thanks-for-purchasing'       => '%s へようこそ。購入後に受け取ったライセンスキーを入力してください。',
                'license-issues'              => 'ライセンスでお困りですか？',
                'license-sync-disclaimer'     => 'セキュリティ更新・機能更新の配信とライセンス管理のため、必要な情報を確認します',
                'license-agreement'           => 'ライセンス契約',
                'privacy-policy'              => 'プライバシーポリシー',
                'tos'                         => '利用規約',
                'dont-have-license-key'       => 'ライセンスキーをお持ちでない場合：',
                'activate-free-version'       => 'フリーバージョンを有効化',
                'have-license-key'            => 'ライセンスキーをお持ちですか？',
                'activate-license'            => 'ライセンスを有効化',
                'agree-activate-license'      => '同意してライセンスを有効化',
                'license-key'                 => 'ライセンスキー',
                'activate-license-message'    => '購入後のメールで受け取ったライセンスキーを入力してください。',
                'cant-find-license-key'       => 'ライセンスキーが見つかりませんか？',
                'connect-header'              => '重要な更新を見逃さないために',
                'opt-in-connect'              => '許可して続ける',
                'connect-message'             => 'セキュリティ・機能更新などの案内を受け取り、基本的なWordPress環境情報を共有できます。互換性改善の参考に使用します。',
                'permissions-extensions_desc' => 'Freemiusはライセンス管理とソフトウェア更新の基盤です',
            ), 'ai-editorial-desk-for-wp' );
        } elseif ( 0 === strpos( strtolower( $locale ), 'en' ) ) {
            // The surrounding WordPress admin may still be Japanese. Keep Freemius'
            // plugin-owned submenu labels aligned with the explicit plugin UI choice.
            fs_override_i18n( array(
                'account'    => 'Account',
                'contact-us' => 'Contact Us',
                'upgrade'    => 'Upgrade',
            ), 'ai-editorial-desk-for-wp' );
        }
    } )();
}
