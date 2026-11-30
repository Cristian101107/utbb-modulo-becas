<?php
declare(strict_types=1);

require_once __DIR__ . '/../../nucleo/comun.php';
require_once __DIR__ . '/includes/consultas.php';

$correo      = trim((string) get('correo'));
$consulto    = isset($_GET['correo']);
$solicitudes = [];
$error       = '';

if ($consulto) {
    if ($correo === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        $error = 'Escribe un correo electrónico válido.';
    } else {
        $solicitudes = bec_solicitudes_por_alumno(0, $correo);
        if (!$solicitudes) {
            $error = 'No encontramos solicitudes registradas con ese correo electrónico.';
        }
    }
}

cabecera('Seguimiento de Becas', '', 'css/modulo.css');
?>

<section class="portada bec-portada">
  <div class="contenedor">
    <span class="insignia insignia--info mb-4">Convocatorias UTBB</span>
    <h1>Seguimiento de Becas y Apoyos Estudiantiles</h1>
    <p class="entradilla">Consulta el estado de todas tus solicitudes de beca o apoyo estudiantil ingresando tu correo electrónico.</p>
  </div>
</section>

<form class="contenedor seccion" method="GET" action="seguimiento.php">
  <h2>Consultar solicitudes por correo</h2>
  <div class="campo">
    <label class="campo__etiqueta" for="correo">Correo electrónico registrado</label>
    <input class="campo__control" type="email" id="correo" name="correo"
           placeholder="Ej. usuario@utbb.edu.mx" value="<?= e($correo) ?>" maxlength="160" required>
  </div>

  <button class="boton boton--primario boton--bloque" type="submit">Buscar mis solicitudes</button>
</form>

<?php if ($error !== ''): ?>
  <div class="contenedor seccion">
    <div class="alerta alerta--error" role="alert">
      <div><p><?= e($error) ?></p></div>
    </div>
  </div>
<?php elseif ($consulto && $solicitudes): ?>
  <div class="contenedor seccion">
    <h2>Resultados de la consulta (<?= count($solicitudes) ?>)</h2>
    <p class="leyenda mb-4">Mostrando las solicitudes asociadas al correo: <strong><?= e($correo) ?></strong></p>

    <?php foreach ($solicitudes as $solicitud): ?>
      <article class="resultado-consulta mb-4">
        <p><strong>Folio:</strong> <?= e($solicitud['folio']) ?></p>
        <p><strong>Beca o apoyo:</strong> <?= e($solicitud['programa']) ?></p>
        <p><strong>Estado de la solicitud:</strong> <?= e(BEC_ESTADOS_SOLICITUD[$solicitud['estado']] ?? $solicitud['estado']) ?></p>
        <p><strong>Fecha de envío:</strong> <?= e(!empty($solicitud['enviado_en']) ? date('d/m/Y', strtotime($solicitud['enviado_en'])) : 'Borrador sin enviar') ?></p>
        <p><strong>Última actualización:</strong> <?= e(date('d/m/Y', strtotime($solicitud['actualizado_en']))) ?></p>
        <p><strong>Beneficio:</strong> <?= e($solicitud['monto_apoyo']) ?></p>
        <?php if (!empty($solicitud['observaciones'])): ?>
          <p><strong>Observaciones del comité:</strong> <?= e($solicitud['observaciones']) ?></p>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php
pie();