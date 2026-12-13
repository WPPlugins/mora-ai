<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Loaded only for the core MySQL wpdb; connection failures must not bail. */
class Morawp_Fatal_Wpdb extends wpdb {
    public function db_connect( $allow_bail = true ) {
        $this->show_errors = false;
        $this->suppress_errors( true );
        return @parent::db_connect( false );
    }
}
