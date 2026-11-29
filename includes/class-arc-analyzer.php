<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

class ARC_Analyzer {

    public function __construct() {
        // Nessuna azione immediata nel costruttore per ora
    }

    /**
     * Normalizza un URL al suo path con slash finale.
     */
    public static function normalize_path( $url ) {
        $path = wp_parse_url( $url, PHP_URL_PATH );
        if ( ! is_string( $path ) || $path === '' ) {
            $path = (string) $url;
        }
        return trailingslashit( '/' . ltrim( $path, '/' ) );
    }

    /**
     * Recupera i redirect configurati in Rank Math, inclusi i conteggi delle hit.
     * @param string $search Termine di ricerca opzionale.
     * @return array Lista di redirect di Rank Math normalizzati.
     */
    public function get_rank_math_redirects( $search = '' ) {
        $redirects = [];

        if ( class_exists( '\\RankMath\\Redirections\\DB' ) ) {
            $result = \RankMath\Redirections\DB::get_redirections( [
                'search'   => $search,
                'status'   => 'any',
                'limit'    => 9999,
                'paged'    => 1,
                'orderby'  => 'id',
                'order'    => 'DESC',
            ] );
            if ( is_array( $result ) && isset( $result['redirections'] ) && is_array( $result['redirections'] ) ) {
                $redirects = $result['redirections'];
            }
        } else {
            global $wpdb;
            $table = $wpdb->prefix . 'rank_math_redirections';
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
                $where  = '';
                $params = [];
                if ( ! empty( $search ) ) {
                    $where    = ' WHERE (sources LIKE %s OR url_to LIKE %s)';
                    $params[] = '%' . $wpdb->esc_like( $search ) . '%';
                    $params[] = '%' . $wpdb->esc_like( $search ) . '%';
                }
                $query = "SELECT * FROM {$table}{$where} ORDER BY id DESC";
                if ( ! empty( $params ) ) {
                    $redirects = $wpdb->get_results( $wpdb->prepare( $query, $params ), ARRAY_A );
                } else {
                    $redirects = $wpdb->get_results( $query, ARRAY_A );
                }
            }
        }

        $normalized = [];
        foreach ( $redirects as $row ) {
            if ( is_object( $row ) ) {
                $row = (array) $row;
            }
            if ( ! is_array( $row ) ) {
                continue;
            }

            $sources = [];
            if ( isset( $row['sources'] ) ) {
                $sources = maybe_unserialize( $row['sources'] );
                if ( ! is_array( $sources ) ) {
                    $sources = [];
                }
            }

            $first_pattern = '';
            if ( ! empty( $sources ) && isset( $sources[0]['pattern'] ) ) {
                $first_pattern = (string) $sources[0]['pattern'];
            }

            $url_from = '';
            if ( $first_pattern !== '' ) {
                $url_from = home_url( '/' . ltrim( $first_pattern, '/' ) );
            }

            $normalized[] = (object) [
                'id'            => isset( $row['id'] ) ? (int) $row['id'] : 0,
                'sources'       => $sources,
                'url_from'      => $url_from,
                'url_to'        => isset( $row['url_to'] ) ? (string) $row['url_to'] : '',
                'type'          => isset( $row['header_code'] ) ? (int) $row['header_code'] : 0,
                'status'        => isset( $row['status'] ) ? (string) $row['status'] : '',
                'hits'          => isset( $row['hits'] ) ? (int) $row['hits'] : 0,
                'last_accessed' => isset( $row['last_accessed'] ) ? (string) $row['last_accessed'] : '',
            ];
        }

        return $normalized;
    }

    /**
     * Recupera i log dei redirect dal database del plugin con paginazione e ricerca.
     * @param array $args Argomenti per la query.
     * @return array Lista di log dei redirect.
     */
    public function get_logged_redirects( $args = [] ) {
        return ARC_DB::get_redirect_logs( $args );
    }

    /**
     * Esegue l'analisi dei redirect per identificare inutilizzati, duplicati, ecc.
     *
     * @param int    $log_limit Limite per i log da recuperare per l'analisi.
     * @param string $search    Termine di ricerca opzionale.
     * @return array Risultati dell'analisi.
     */
    public function analyze_redirects( $log_limit = 1000, $search = '' ) {
        $rank_math_redirects = $this->get_rank_math_redirects( $search );
        $logged_redirects_all = ARC_DB::get_redirect_logs( [ 'limit' => $log_limit, 'order' => 'ASC', 'search' => $search ] );

        // Mappa i log del nostro plugin per un accesso più rapido e per l'ultimo accesso
        $logged_paths = [];
        $last_access_times = [];
        foreach ( $logged_redirects_all as $log ) {
            $path = self::normalize_path( $log->old_url );
            $logged_paths[ $path ] = true;
            if ( ! isset( $last_access_times[ $path ] ) || $log->access_time > $last_access_times[ $path ] ) {
                $last_access_times[ $path ] = $log->access_time;
            }
        }

        // Identificare redirect di Rank Math mai usati e quelli che puntano alla homepage
        $unused_redirects = [];
        $homepage_redirects = [];
        $site_url = trailingslashit( home_url() );

        foreach ( $rank_math_redirects as $rm_redirect ) {
            $rm_redirect_hits = (int) $rm_redirect->hits;
            $from_path        = self::normalize_path( $rm_redirect->url_from );

            // Un redirect è considerato inutilizzato se:
            // 1. Il suo 'hits' in Rank Math è 0
            // E
            // 2. Non è stato loggato dal nostro plugin
            if ( $rm_redirect_hits === 0 && ! isset( $logged_paths[ $from_path ] ) ) {
                $unused_redirects[] = $rm_redirect;
            }

            // Check for redirects to homepage
            $to_url_slashed = trailingslashit( $rm_redirect->url_to );
            if ( $to_url_slashed === $site_url ) {
                $homepage_redirects[] = $rm_redirect;
            }
        }

        return [
            'rank_math_redirects'     => $rank_math_redirects,
            'logged_redirects_all'    => $logged_redirects_all,
            'unused_redirects'        => $unused_redirects,
            'homepage_redirects'      => $homepage_redirects,
            'most_accessed_redirects' => ARC_DB::get_most_accessed_redirects( 5, 30 ),
            'least_accessed_redirects'=> ARC_DB::get_least_accessed_redirects( 5, 30 ),
            'last_access_times'       => $last_access_times,
        ];
    }
}