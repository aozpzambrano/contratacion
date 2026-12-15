<?php

return [
    /*
     | «Liberado» (acta de entrega-recepción en el establecimiento / acta de liberación).
     | Desactivado por ahora: se ocultan el estado, la carga del acta y la acción masiva «Liberado».
     | Para activarlo: ENTREGAS_LIBERACION_HABILITADA=true en .env (y php artisan config:clear).
     */
    'liberacion_habilitada' => (bool) env('ENTREGAS_LIBERACION_HABILITADA', false),
];
