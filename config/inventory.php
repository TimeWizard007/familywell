<?php

return [
    // Optional Open Food Facts product API origin. Tests may override this; production stays on the public host.
    'off_base' => env('INVENTORY_OFF_BASE', 'https://world.openfoodfacts.org'),

    // External OFF image bytes stay off until image licensing (CC BY-SA, packaging rights, private
    // family storage) can be established. Metadata lookup and ordinary manual photo upload stay available.
    'off_accept_images' => (bool) env('INVENTORY_OFF_ACCEPT_IMAGES', false),
];
