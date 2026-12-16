# Entrega 20m — Orden de botones, En ejecución/Finalizados como el Contractual e importación de usuarios

- Compras Estratégicas: botones en el orden Con orden de compra, En trámite, Devueltos, En ejecución, Finalizados. «En ejecución» y «Finalizados» muestran lo mismo que el Tablero Contractual (cifras, detalle con administrador, entregas, multas, trámite de pago, acta final) y exportan lo mismo (Excel y CSV).
- Vistas compartidas en `resources/views/filament/pages/partials/`.
- Comando `php artisan usuarios:importar archivo.xlsx [--ejecutar]`: sin `--ejecutar` solo revisa. Usuarios nuevos: clave inicial = correo antes del dominio y cambio obligatorio al ingresar; los existentes (por cédula o correo) se actualizan sin tocar su clave. Roles: «Compras - Jefe» → COMPRAS_JEFE, «Compras - Analista» → COMPRAS_ANALISTA. El Excel no se guarda en el proyecto.
