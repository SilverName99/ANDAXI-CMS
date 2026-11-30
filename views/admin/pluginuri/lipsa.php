<?php
require_once __DIR__ . '/../componente/_incarca.php';
// O cheie de plugin necunoscută, internă sau neportată (PluginuriController::detaliu, 404): nu spune nimic despre ea.
?>
<p class="adm-plugin-detaliu__inapoi"><a href="/admin/pluginuri">← Toate pluginurile</a></p>
<?php admin_componenta('mesaj', ['tip' => 'avertisment', 'titlu' => 'Pluginul nu există.', 'text' => 'Alege unul din lista pluginurilor.']); ?>
