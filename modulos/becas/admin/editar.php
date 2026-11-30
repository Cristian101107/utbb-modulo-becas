<?php
/**
 * MÓDULO BECAS · Alta y modificación de convocatorias
 * Explorador Vocacional UTBB
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../nucleo/comun.php';

requerir_rol('editor', 'coordinacion');

require_once __DIR__ . '/../includes/consultas.php';

$categoriasPermitidas = BEC_TIPOS;
$estadosPermitidos    = BEC_ESTADOS;

$id       = entero(get('id'));
$registro = null;

if ($id !== null) {
    $registro = bec_obtener($id);
    if ($registro === null) {
        no_encontrado('La convocatoria no existe.');
    }
}

if ($registro !== null && isset($registro['carrera_id']) && $registro['carrera_id'] !== null) {
    requerir_carrera((int) $registro['carrera_id']);
}

$datos = [
    'carrera_id'        => $registro !== null ? ($registro['carrera_id'] ?? '') : (rol() === 'editor' ? (carrera_del_usuario() ?? '') : ''),
    'titulo'            => $registro['titulo']          ?? '',
    'tipo'              => $registro['tipo']            ?? 'academica',
    'monto'             => $registro['monto']           ?? '',
    'promedio_minimo'   => isset($registro['promedio_minimo']) ? number_format((float) $registro['promedio_minimo'], 1, '.', '') : '8.0',
    'cupo'              => $registro['cupo']            ?? '',
    'apertura'          => $registro['apertura']        ?? date('Y-m-d'),
    'cierre'            => $registro['cierre']          ?? date('Y-m-d', strtotime('+30 days')),
    'estado'            => $registro['estado']          ?? 'activa',
    'documentos_claves' => $registro !== null ? ($registro['documentos_claves'] ?? []) : ['identificacion', 'kardex'],
    'resumen'           => $registro['resumen']         ?? '',
    'requisitos'        => $registro['requisitos']      ?? '',
];

$errores = [];

$validarFechaIso = static function (string $fecha): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $fecha);
    return $dt !== false && $dt->format('Y-m-d') === $fecha;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificar_token();

    $limpiar = static fn(string $v): string => trim(str_replace("\0", '', $v));

    $carreraRaw               = $limpiar((string) post('carrera_id'));
    $datos['carrera_id']      = ($carreraRaw === '') ? null : entero($carreraRaw);
    $datos['titulo']          = $limpiar((string) post('titulo'));
    $datos['tipo']            = $limpiar((string) post('tipo'));
    $datos['monto']           = $limpiar((string) post('monto'));
    $datos['promedio_minimo'] = str_replace(',', '.', $limpiar((string) post('promedio_minimo')));
    $cupoRaw                  = $limpiar((string) post('cupo'));
    $datos['cupo']            = ($cupoRaw === '') ? null : entero($cupoRaw);
    $datos['apertura']        = $limpiar((string) post('apertura'));
    $datos['cierre']          = $limpiar((string) post('cierre'));
    $datos['estado']          = $limpiar((string) post('estado'));
    $datos['resumen']         = $limpiar((string) post('resumen'));
    $datos['requisitos']      = $limpiar((string) post('requisitos'));

    $postDocs = $_POST['documentos_claves'] ?? [];
    $datos['documentos_claves'] = is_array($postDocs)
        ? array_values(array_intersect(array_keys(BEC_CATALOGO_DOCUMENTOS), $postDocs))
        : [];

    if (rol() === 'editor') {
        $datos['carrera_id'] = carrera_del_usuario();
        if ($datos['carrera_id'] === null) {
            $errores['carrera_id'] = 'Tu cuenta de editor no tiene carrera asignada.';
        }
    } elseif ($datos['carrera_id'] !== null && carrera($datos['carrera_id']) === null) {
        $errores['carrera_id'] = 'Selecciona una carrera válida o deja "Todas las carreras".';
    }

    if ($datos['titulo'] === '') {
        $errores['titulo'] = 'El nombre de la beca es obligatorio.';
    } elseif (mb_strlen($datos['titulo']) > 160) {
        $errores['titulo'] = 'El nombre no puede pasar de 160 caracteres.';
    }

    if (!array_key_exists($datos['tipo'], $categoriasPermitidas)) {
        $errores['tipo'] = 'Selecciona un tipo de beca válido.';
    }

    if ($datos['monto'] === '') {
        $errores['monto'] = 'El beneficio o monto de apoyo es obligatorio.';
    } elseif (mb_strlen($datos['monto']) > 120) {
        $errores['monto'] = 'El beneficio no puede exceder 120 caracteres.';
    }

    if (!preg_match('/^(10(\.0)?|[0-9](\.[0-9])?)$/', $datos['promedio_minimo'])) {
        $errores['promedio_minimo'] = 'Indica un promedio entre 0.0 y 10.0 (ej. 8.5).';
    }

    if ($datos['cupo'] !== null && $datos['cupo'] < 1) {
        $errores['cupo'] = 'El cupo debe ser mayor a 0 o dejarse vacío.';
    }

    if (!$validarFechaIso($datos['apertura'])) {
        $errores['apertura'] = 'Indica una fecha de inicio válida.';
    }

    if (!$validarFechaIso($datos['cierre'])) {
        $errores['cierre'] = 'Indica una fecha de cierre válida.';
    } elseif (!isset($errores['apertura']) && $datos['cierre'] < $datos['apertura']) {
        $errores['cierre'] = 'La fecha de cierre no puede ser anterior a la de inicio.';
    }

    if (!array_key_exists($datos['estado'], $estadosPermitidos)) {
        $errores['estado'] = 'Selecciona un estado válido.';
    }

    if ($datos['resumen'] === '') {
        $errores['resumen'] = 'La descripción es obligatoria (se muestra en el catálogo).';
    }

    if ($datos['requisitos'] === '') {
        $errores['requisitos'] = 'Captura al menos un requisito para los aspirantes.';
    }

    if (!$errores) {
        try {
            if ($registro === null) {
                bec_crear($datos, (int) usuario()['id']);
                mensaje('exito', 'Beca creada correctamente y sincronizada con el catálogo.');
            } else {
                bec_actualizar((int) $registro['id'], $datos);
                mensaje('exito', 'Cambios guardados correctamente.');
            }

            redirigir('index.php');
        } catch (Throwable $e) {
            error_log('Error al guardar convocatoria: ' . $e->getMessage());
            $errores['general'] = 'No fue posible guardar la convocatoria.'
                . ((defined('DESARROLLO') && DESARROLLO) ? ' (' . $e->getMessage() . ')' : '');
        }
    }
}

cabecera($registro ? 'Editar beca' : 'Nueva beca', '', '../css/modulo.css');
?>

<main class="contenedor seccion">

  <nav aria-label="Ruta">
    <ol class="migas">
      <li><a href="<?= RUTA_BASE ?>/panel.php">Panel</a></li>
      <li><a href="index.php">Becas y apoyos</a></li>
      <li aria-current="page"><?= $registro ? 'Editar' : 'Nueva' ?></li>
    </ol>
  </nav>

  <header class="fila fila--separada mb-6">
    <h1 class="sin-margen"><?= $registro ? 'Editar beca / convocatoria' : 'Nueva beca / convocatoria' ?></h1>
  </header>

  <?php if ($errores): ?>
    <aside class="alerta alerta--error mb-6" role="alert">
      <p><span class="alerta__titulo">Revisa los datos.</span>
         Hay <?= count($errores) ?> campo<?= count($errores) === 1 ? '' : 's' ?> con problemas.</p>
      <?php if (isset($errores['general'])): ?><p><?= e($errores['general']) ?></p><?php endif; ?>
    </aside>
  <?php endif; ?>

  <form class="formulario" method="POST" action="" novalidate>
    <?= campo_token() ?>

    <fieldset class="grupo-campos">
      <legend class="grupo-campos__titulo">Datos generales (Catálogo y Ficha)</legend>

      <div class="campo <?= isset($errores['carrera_id']) ? 'campo--invalido' : '' ?>">
        <label class="campo__etiqueta" for="carrera_id">Carrera aplicable</label>
        <select class="campo__control" id="carrera_id" name="carrera_id" <?= rol() === 'editor' ? 'disabled' : '' ?>>
          <option value="" <?= ($datos['carrera_id'] === '' || $datos['carrera_id'] === null) ? 'selected' : '' ?>>Todas las carreras (General)</option>
          <?php foreach (carreras() as $c): ?>
            <option value="<?= (int) $c['id'] ?>" <?= (int) $datos['carrera_id'] === (int) $c['id'] ? 'selected' : '' ?>>
              <?= e($c['nombre']) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <?php if (rol() === 'editor'): ?>
          <input type="hidden" name="carrera_id" value="<?= (int) carrera_del_usuario() ?>">
          <small class="campo__ayuda">Como editor, trabajas sobre tu carrera asignada.</small>
        <?php endif; ?>
        <?php if (isset($errores['carrera_id'])): ?>
          <small class="campo__error"><?= e($errores['carrera_id']) ?></small>
        <?php endif; ?>
      </div>

      <div class="campo <?= isset($errores['titulo']) ? 'campo--invalido' : '' ?>">
        <label class="campo__etiqueta" for="titulo">
          Nombre de la beca <span class="campo__requerido" aria-hidden="true">*</span>
        </label>
        <input class="campo__control" type="text" id="titulo" name="titulo"
               placeholder="Ej. Beca Académica"
               value="<?= e((string) $datos['titulo']) ?>" maxlength="160" required>
        <?php if (isset($errores['titulo'])): ?>
          <small class="campo__error"><?= e($errores['titulo']) ?></small>
        <?php endif; ?>
      </div>

      <div class="becas-grid becas-grid--2">
        <div class="campo <?= isset($errores['tipo']) ? 'campo--invalido' : '' ?>">
          <label class="campo__etiqueta" for="tipo">
            Tipo de beca <span class="campo__requerido" aria-hidden="true">*</span>
          </label>
          <select class="campo__control" id="tipo" name="tipo">
            <?php foreach ($categoriasPermitidas as $claveTipo => $etiquetaTipo): ?>
              <option value="<?= e($claveTipo) ?>" <?= $datos['tipo'] === $claveTipo ? 'selected' : '' ?>><?= e($etiquetaTipo) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if (isset($errores['tipo'])): ?>
            <small class="campo__error"><?= e($errores['tipo']) ?></small>
          <?php endif; ?>
        </div>

        <div class="campo <?= isset($errores['monto']) ? 'campo--invalido' : '' ?>">
          <label class="campo__etiqueta" for="monto">
            Beneficio / Monto de apoyo <span class="campo__requerido" aria-hidden="true">*</span>
          </label>
          <input class="campo__control" type="text" id="monto" name="monto"
                 placeholder="Ej. Exención del 50% de colegiatura"
                 value="<?= e((string) $datos['monto']) ?>" maxlength="120" required>
          <?php if (isset($errores['monto'])): ?>
            <small class="campo__error"><?= e($errores['monto']) ?></small>
          <?php endif; ?>
        </div>
      </div>

      <div class="becas-grid becas-grid--2">
        <div class="campo <?= isset($errores['promedio_minimo']) ? 'campo--invalido' : '' ?>">
          <label class="campo__etiqueta" for="promedio_minimo">
            Promedio mínimo requerido <span class="campo__requerido" aria-hidden="true">*</span>
          </label>
          <input class="campo__control" type="number" id="promedio_minimo" name="promedio_minimo"
                 min="0" max="10" step="0.1"
                 value="<?= e((string) $datos['promedio_minimo']) ?>" required>
          <?php if (isset($errores['promedio_minimo'])): ?>
            <small class="campo__error"><?= e($errores['promedio_minimo']) ?></small>
          <?php endif; ?>
        </div>

        <div class="campo <?= isset($errores['cupo']) ? 'campo--invalido' : '' ?>">
          <label class="campo__etiqueta" for="cupo">Cupo máximo (opcional)</label>
          <input class="campo__control" type="number" id="cupo" name="cupo"
                 min="1" placeholder="Sin límite si se deja vacío"
                 value="<?= e((string) ($datos['cupo'] ?? '')) ?>">
          <?php if (isset($errores['cupo'])): ?>
            <small class="campo__error"><?= e($errores['cupo']) ?></small>
          <?php endif; ?>
        </div>
      </div>

      <div class="becas-grid becas-grid--3">
        <div class="campo <?= isset($errores['apertura']) ? 'campo--invalido' : '' ?>">
          <label class="campo__etiqueta" for="apertura">
            Fecha de inicio <span class="campo__requerido" aria-hidden="true">*</span>
          </label>
          <input class="campo__control" type="date" id="apertura" name="apertura"
                 value="<?= e((string) $datos['apertura']) ?>" required>
          <?php if (isset($errores['apertura'])): ?>
            <small class="campo__error"><?= e($errores['apertura']) ?></small>
          <?php endif; ?>
        </div>

        <div class="campo <?= isset($errores['cierre']) ? 'campo--invalido' : '' ?>">
          <label class="campo__etiqueta" for="cierre">
            Fecha de cierre <span class="campo__requerido" aria-hidden="true">*</span>
          </label>
          <input class="campo__control" type="date" id="cierre" name="cierre"
                 value="<?= e((string) $datos['cierre']) ?>" required>
          <?php if (isset($errores['cierre'])): ?>
            <small class="campo__error"><?= e($errores['cierre']) ?></small>
          <?php endif; ?>
        </div>

        <div class="campo <?= isset($errores['estado']) ? 'campo--invalido' : '' ?>">
          <label class="campo__etiqueta" for="estado">Estado de la beca</label>
          <select class="campo__control" id="estado" name="estado">
            <?php foreach ($estadosPermitidos as $clave => $etiqueta): ?>
              <option value="<?= e((string) $clave) ?>" <?= $datos['estado'] === $clave ? 'selected' : '' ?>><?= e((string) $etiqueta) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if (isset($errores['estado'])): ?>
            <small class="campo__error"><?= e($errores['estado']) ?></small>
          <?php endif; ?>
        </div>
      </div>
    </fieldset>

    <fieldset class="grupo-campos">
      <legend class="grupo-campos__titulo">Descripción, requisitos y documentos oficiales</legend>

      <div class="campo <?= isset($errores['resumen']) ? 'campo--invalido' : '' ?>">
        <label class="campo__etiqueta" for="resumen">
          Descripción de la beca <span class="campo__requerido" aria-hidden="true">*</span>
        </label>
        <textarea class="campo__control" id="resumen" name="resumen" rows="3" required><?= e((string) $datos['resumen']) ?></textarea>
        <small class="campo__ayuda">Se muestra en la tarjeta del catálogo público y en la ficha de detalle.</small>
        <?php if (isset($errores['resumen'])): ?>
          <small class="campo__error"><?= e($errores['resumen']) ?></small>
        <?php endif; ?>
      </div>

      <div class="campo <?= isset($errores['requisitos']) ? 'campo--invalido' : '' ?>">
        <label class="campo__etiqueta" for="requisitos">
          Requisitos principales (uno por línea) <span class="campo__requerido" aria-hidden="true">*</span>
        </label>
        <textarea class="campo__control" id="requisitos" name="requisitos" rows="5"
                  placeholder="Escribe cada requisito en una línea nueva..." required><?= e((string) $datos['requisitos']) ?></textarea>
        <small class="campo__ayuda">Cada línea se mostrará en la ficha pública de la convocatoria.</small>
        <?php if (isset($errores['requisitos'])): ?>
          <small class="campo__error"><?= e($errores['requisitos']) ?></small>
        <?php endif; ?>
      </div>

      <div class="campo">
        <span class="campo__etiqueta">Documentos que deberá adjuntar el aspirante (PDF, JPG o PNG)</span>
        <small class="campo__ayuda">Marca exactamente los documentos que pide esta convocatoria. Si no seleccionas ninguno, la postulación no pedirá subir archivos.</small>
        <?php foreach (BEC_CATALOGO_DOCUMENTOS as $claveDoc => $etiquetaDoc): ?>
          <label class="opcion">
            <input type="checkbox" name="documentos_claves[]" value="<?= e($claveDoc) ?>"
                   <?= in_array($claveDoc, $datos['documentos_claves'], true) ? 'checked' : '' ?>>
            <span><?= e($etiquetaDoc) ?></span>
          </label>
        <?php endforeach; ?>
      </div>
    </fieldset>

    <footer class="fila">
      <button class="boton boton--primario" type="submit">
        <?= $registro ? 'Guardar cambios' : 'Publicar beca' ?>
      </button>
      <a class="boton boton--secundario" href="index.php">Cancelar</a>
    </footer>
  </form>

</main>

<?php
pie();