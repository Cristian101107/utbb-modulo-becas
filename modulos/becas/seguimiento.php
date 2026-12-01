<?php
declare(strict_types=1);

require_once __DIR__ . '/../../nucleo/comun.php';

requerir_rol('aspirante');

require_once __DIR__ . '/includes/consultas.php';

$usuario      = usuario();
$usuarioId    = (int) ($usuario['id'] ?? 0);
$correoSesion = mb_strtolower(trim((string) ($usuario['correo'] ?? '')));

$correoIngresado = '';
$envioFormulario = false;
$solicitudes     = [];
$error           = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificar_token();
    $envioFormulario = true;
    $correoIngresado = trim((string) post('correo'));

    if ($correoIngresado === '' || !filter_var($correoIngresado, FILTER_VALIDATE_EMAIL)) {
        $error = 'Escribe un correo electrónico válido.';
    } elseif (mb_strtolower($correoIngresado) !== $correoSesion) {
        $error = 'El correo ingresado no coincide con el de tu cuenta iniciada.';
    } else {
        $solicitudes = bec_solicitudes_por_alumno($usuarioId, $correoSesion);
        if (!$solicitudes) {
            $error = 'No encontramos solicitudes registradas con tu correo electrónico.';
        }
    }
}

cabecera('Seguimiento de Becas', '', 'css/modulo.css');
?>

<section class="portada bec-portada">
  <div class="contenedor">
    <div class="fila fila--separada mb-4">
      <span class="insignia insignia--info">Convocatorias UTBB</span>
      <a class="boton boton--secundario" href="index.php">← Volver al catálogo de becas</a>
    </div>
    <h1>Seguimiento de Becas y Apoyos Estudiantiles</h1>
    <p class="entradilla">Ingresa tu correo electrónico registrado para consultar el estado de tus solicitudes.</p>
  </div>
</section>

<form class="contenedor seccion" method="POST" action="seguimiento.php" novalidate>
  <?= campo_token() ?>
  <h2>Consultar solicitudes por correo</h2>
  <div class="campo">
    <label class="campo__etiqueta" for="correo">Correo electrónico registrado</label>
    <input class="campo__control" type="email" id="correo" name="correo"
           placeholder="Escribe tu correo electrónico" value="<?= e($correoIngresado) ?>" maxlength="160" required>
  </div>

  <button class="boton boton--primario boton--bloque" type="submit">Buscar mis solicitudes</button>
</form>

<?php if ($error !== ''): ?>
  <div class="contenedor seccion">
    <div class="alerta alerta--error" role="alert">
      <div><p><?= e($error) ?></p></div>
    </div>
  </div>
<?php elseif ($envioFormulario && $solicitudes): ?>
  <div class="contenedor seccion">
    <header class="fila fila--separada mb-4">
      <h2 class="sin-margen">Resultados de la consulta (<?= count($solicitudes) ?>)</h2>
      <a class="boton boton--secundario" href="index.php">← Volver al catálogo</a>
    </header>
    <p class="leyenda mb-4">Mostrando las solicitudes asociadas al correo: <strong><?= e($correoSesion) ?></strong></p>

    <div class="bec-tabla-contenedor">
      <table class="bec-tabla-seguimiento">
        <thead>
          <tr>
            <th>Folio</th>
            <th>Beca o apoyo</th>
            <th>Beneficio</th>
            <th>Estado</th>
            <th>Fecha de envío</th>
            <th>Actualización</th>
            <th>Observaciones</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($solicitudes as $solicitud): ?>
            <?php
              $estClave = (string) ($solicitud['estado'] ?? 'enviada');
              $estTexto = BEC_ESTADOS_SOLICITUD[$estClave] ?? $estClave;
              $estClase = match ($estClave) {
                  'aprobada'    => 'beca-estado--activa',
                  'rechazada'   => 'beca-estado--rechazada',
                  'en_revision' => 'beca-estado--proxima',
                  default       => 'beca-estado--cerrada',
              };
            ?>
            <tr>
              <td><strong><?= e($solicitud['folio']) ?></strong></td>
              <td><?= e($solicitud['programa']) ?></td>
              <td><?= e($solicitud['monto_apoyo']) ?></td>
              <td>
                <mark class="beca-estado <?= e($estClase) ?>"><?= e($estTexto) ?></mark>
              </td>
              <td><?= e(!empty($solicitud['enviado_en']) ? date('d/m/Y', strtotime($solicitud['enviado_en'])) : 'Sin enviar') ?></td>
              <td><?= e(date('d/m/Y', strtotime($solicitud['actualizado_en']))) ?></td>
              <td><?= !empty($solicitud['observaciones']) ? e($solicitud['observaciones']) : '—' ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<?php
pie();