<?php
/**
 * Converteert enkelvoudige picknicktafel-producten naar variabele producten met maat-variaties.
 *
 * Gebruik via Local Shell:
 *   wp eval-file /pad/naar/convert-to-variable-products.php
 *
 * Of met expliciet WordPress-pad (indien nodig):
 *   wp eval-file /pad/naar/convert-to-variable-products.php --path=/app/public
 */

if ( ! defined( 'ABSPATH' ) ) {
    echo "Voer dit script uit via WP-CLI: wp eval-file convert-to-variable-products.php\n";
    exit;
}

if ( ! class_exists( 'WC_Product_Variable' ) ) {
    echo "WooCommerce is niet actief. Zorg dat WooCommerce geactiveerd is.\n";
    exit;
}

// ---------------------------------------------------------------------------
// Product-definitie: naam => [ maat => prijs, ... ]
// ---------------------------------------------------------------------------
$product_series = [
    'Picknicktafel Nevada' => [
        '160 cm' => '454.00',
        '180 cm' => '514.25',
        '200 cm' => '562.65',
        '250 cm' => '598.00',
        '300 cm' => '726.00',
        '400 cm' => '961.95',
        '500 cm' => '1119.25',
    ],
    'Picknicktafel Missouri' => [
        '200 cm' => '961.95',
        '250 cm' => '1020.00',
        '300 cm' => '1264.45',
        '400 cm' => '1506.45',
    ],
    'Picknicktafel Boston' => [
        '200 cm' => '845.00',
        '300 cm' => '1029.00',
        '400 cm' => '1265.00',
    ],
];

// Zoekterm per serie (het unieke deel van de productnaam)
$series_keywords = [
    'Picknicktafel Nevada'   => 'Nevada',
    'Picknicktafel Missouri' => 'Missouri',
    'Picknicktafel Boston'   => 'Boston',
];

// ---------------------------------------------------------------------------
// Hulpfunctie: vind alle producten waarvan de titel het zoekwoord bevat
// ---------------------------------------------------------------------------
function find_products_by_keyword( string $keyword ): array {
    global $wpdb;

    $results = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT ID, post_title, post_status
             FROM {$wpdb->posts}
             WHERE post_type = 'product'
               AND post_status IN ('publish','draft','private','pending')
               AND post_title LIKE %s
             ORDER BY ID ASC",
            '%' . $wpdb->esc_like( $keyword ) . '%'
        )
    );

    return $results ?: [];
}

// ---------------------------------------------------------------------------
// Verwerk elke serie
// ---------------------------------------------------------------------------
foreach ( $product_series as $series_name => $variations_map ) {
    $keyword = $series_keywords[ $series_name ];
    echo "\n========================================\n";
    echo "Verwerken: {$series_name}\n";
    echo "========================================\n";

    $found = find_products_by_keyword( $keyword );

    if ( empty( $found ) ) {
        echo "  Geen bestaande producten gevonden voor '{$keyword}'.\n";
        echo "  Maak een nieuw variabel product aan.\n";
        $base_id      = null;
        $to_delete    = [];
    } else {
        echo "  Gevonden producten:\n";
        foreach ( $found as $row ) {
            echo "    [{$row->ID}] {$row->post_title} ({$row->post_status})\n";
        }
        $base_id   = (int) $found[0]->ID;
        $to_delete = array_slice( $found, 1 );
        echo "  Basis-product: [{$base_id}] {$found[0]->post_title}\n";
    }

    // ------------------------------------------------------------------
    // Stap 1: maak/update het variabele product
    // ------------------------------------------------------------------
    if ( $base_id ) {
        // Verwijder eerst eventuele bestaande variaties van dit product
        $old_children = get_posts( [
            'post_type'      => 'product_variation',
            'post_parent'    => $base_id,
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ] );
        foreach ( $old_children as $child_id ) {
            wp_delete_post( (int) $child_id, true );
            echo "  Verwijderd: bestaande variatie ID {$child_id}\n";
        }

        // Laad als variabel product (type wijzigen via term)
        wp_set_object_terms( $base_id, 'variable', 'product_type' );
        $variable_product = new WC_Product_Variable( $base_id );
    } else {
        $variable_product = new WC_Product_Variable();
    }

    $variable_product->set_name( $series_name );
    $variable_product->set_status( 'publish' );
    $variable_product->set_catalog_visibility( 'visible' );
    $variable_product->set_sold_individually( false );

    // ------------------------------------------------------------------
    // Stap 2: stel het attribuut "Maat" in (custom, geen taxonomie)
    // ------------------------------------------------------------------
    $attribute = new WC_Product_Attribute();
    $attribute->set_id( 0 );                          // 0 = custom attribuut
    $attribute->set_name( 'Maat' );
    $attribute->set_options( array_keys( $variations_map ) );
    $attribute->set_position( 0 );
    $attribute->set_visible( true );
    $attribute->set_variation( true );

    $variable_product->set_attributes( [ $attribute ] );

    // Bewaar het product
    $variable_product_id = $variable_product->save();
    echo "  Variabel product opgeslagen (ID: {$variable_product_id})\n";

    // ------------------------------------------------------------------
    // Stap 3: maak variaties aan
    // ------------------------------------------------------------------
    foreach ( $variations_map as $size => $price ) {
        $variation = new WC_Product_Variation();
        $variation->set_parent_id( $variable_product_id );
        $variation->set_status( 'publish' );
        $variation->set_attributes( [ 'maat' => $size ] );
        $variation->set_regular_price( $price );
        $variation->set_manage_stock( false );
        $variation_id = $variation->save();
        echo "  Variatie aangemaakt: {$size} → €{$price} (ID: {$variation_id})\n";
    }

    // Synchroniseer prijsbereik van het hoofd-product
    WC_Product_Variable::sync( $variable_product_id );
    echo "  Prijsbereik gesynchroniseerd.\n";

    // ------------------------------------------------------------------
    // Stap 4: verwijder overtollige enkelvoudige producten
    // ------------------------------------------------------------------
    foreach ( $to_delete as $row ) {
        $deleted = wp_delete_post( (int) $row->ID, true );
        if ( $deleted ) {
            echo "  Verwijderd: [{$row->ID}] {$row->post_title}\n";
        } else {
            echo "  FOUT bij verwijderen: [{$row->ID}] {$row->post_title}\n";
        }
    }

    echo "  Klaar: {$series_name} is nu een variabel product.\n";
}

echo "\n=== Script voltooid ===\n";
