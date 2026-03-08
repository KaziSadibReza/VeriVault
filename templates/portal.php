<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo( 'charset' ); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo esc_html( \VeriVault\Database\Schema::get_setting( 'portal_name', 'VeriVault' ) ); ?> — Document Portal</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php
    $dev_port = defined('VERIVAULT_DEV_PORT') ? VERIVAULT_DEV_PORT : 5173;
    $is_dev   = defined('VERIVAULT_DEV_MODE') && VERIVAULT_DEV_MODE;

    if ( $is_dev ) {
        $dev = 'http://localhost:' . $dev_port;
        ?>
        <script type="module">
            import RefreshRuntime from "<?php echo esc_url( $dev ); ?>/@react-refresh"
            RefreshRuntime.injectIntoGlobalHook(window)
            window.$RefreshReg$ = () => {}
            window.$RefreshSig$ = () => (type) => type
            window.__vite_plugin_react_preamble_installed__ = true
        </script>
        <script type="module" src="<?php echo esc_url( $dev ); ?>/@vite/client"></script>
        <?php
    } else {
        $css_url = VERIVAULT_ASSETS . 'css/portal.css';
        echo '<link rel="stylesheet" href="' . esc_url( $css_url ) . '?v=' . VERIVAULT_VERSION . '">';
    }
    ?>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif; background: #0a0a0f; color: #e4e4e7; }
        #verivault-portal { min-height: 100vh; }
    </style>
</head>
<body>
    <div id="verivault-portal"></div>

    <?php
    $portal_config = base64_encode( wp_json_encode([
        'apiUrl'               => esc_url_raw( rest_url( 'verivault/v1/' ) ),
        'version'              => VERIVAULT_VERSION,
        'portalName'           => \VeriVault\Database\Schema::get_setting( 'portal_name', '' ),
        'portalLogoUrl'        => \VeriVault\Database\Schema::get_setting( 'portal_logo_url', '' ),
        'maxFileSizeMb'        => (int) \VeriVault\Database\Schema::get_setting( 'max_file_size_mb', '50' ),
        'allowedFileTypes'     => \VeriVault\Database\Schema::get_setting( 'allowed_file_types', 'pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png,zip' ),
        'browseProjectsEnabled' => \VeriVault\Database\Schema::get_setting( 'browse_projects_enabled', '1' ),
    ]) );
    ?>
    <script>
        (function(){var _0x=atob('<?php echo $portal_config; ?>');window.VeriVaultPortal=JSON.parse(_0x);})();
    </script>

    <?php if ( $is_dev ) : ?>
        <script type="module" src="<?php echo esc_url( $dev ); ?>/src/portal.tsx"></script>
    <?php else : ?>
        <script type="module" src="<?php echo esc_url( VERIVAULT_ASSETS . 'js/portal.js' ); ?>?v=<?php echo VERIVAULT_VERSION; ?>"></script>
    <?php endif; ?>
</body>
</html>
