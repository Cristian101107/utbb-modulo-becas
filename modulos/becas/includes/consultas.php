<?php
/**
 * MÓDULO BECAS · Capa de consultas PDO (Pública, Comité y Administración)
 * Explorador Vocacional UTBB
 */

declare(strict_types=1);

const BEC_TIPOS = [
    'academica'      => 'Académica',
    'socioeconomica' => 'Socioeconómica',
    'deportiva'      => 'Deportiva',
    'alimenticia'    => 'Alimenticia',
    'federal'        => 'Programa Federal',
];

const BEC_ESTADOS_SOLICITUD = [
    'borrador'    => 'Borrador',
    'enviada'     => 'Enviada',
    'en_revision' => 'En revisión',
    'aprobada'    => 'Aprobada',
    'rechazada'   => 'Rechazada',
];

const BEC_ESTADOS = [
    'activa'   => 'Activa',
    'proxima'  => 'Próxima',
    'borrador' => 'Borrador',
    'cerrada'  => 'Cerrada',
];

const BEC_CATALOGO_DOCUMENTOS = [
    'identificacion'       => 'Identificación oficial o credencial vigente UTBB',
    'kardex'               => 'Kardex o constancia de calificaciones del cuatrimestre anterior',
    'comprobante_ingreso'  => 'Comprobante de ingresos familiares reciente',
    'estudio_socio'        => 'Formato de estudio socioeconómico',
    'constancia_actividad' => 'Constancia de participación deportiva o cultural vigente',
    'carta_motivos'        => 'Carta de exposición de motivos firmada',
    'curp'                 => 'CURP actualizada',
];

function bec_clase_estado(string $estado): string
{
    return 'beca-estado beca-estado--' . $estado;
}

/** Cierra automáticamente en BD las convocatorias cuya fecha de cierre ya venció. */
function bec_cerrar_vencidas(): void
{
    $con = bd()->prepare(
        "UPDATE bec_programas
            SET estado = 'cerrada', activa = 0
          WHERE estado IN ('activa', 'proxima')
            AND fecha_cierre < CURDATE()"
    );
    $con->execute();
}

/** Devuelve un arreglo asociativo [clave => etiqueta_oficial] de los documentos requeridos. */
function bec_parsear_documentos(?string $raw, int $requiereFlag = 1): array
{
    if ($requiereFlag === 0) {
        return [];
    }

    $claves = [];
    if ($raw !== null && trim($raw) !== '') {
        $decodificado = json_decode($raw, true);
        if (is_array($decodificado)) {
            $claves = $decodificado;
        }
    } elseif ($requiereFlag === 1) {
        $claves = ['identificacion', 'kardex'];
    }

    $resultado = [];
    foreach ($claves as $clave) {
        if (is_string($clave) && array_key_exists($clave, BEC_CATALOGO_DOCUMENTOS)) {
            $resultado[$clave] = BEC_CATALOGO_DOCUMENTOS[$clave];
        }
    }

    return $resultado;
}

/* =========================================================================
   FUNCIONES PÚBLICAS Y DE POSTULACIÓN
   ========================================================================= */

/** Lista los programas visibles en el catálogo público (activas y próximas). */
function bec_listar_programas(string $busqueda = '', string $tipo = '', string $modalidad = ''): array
{
    bec_cerrar_vencidas();

    $condiciones = ["p.estado IN ('activa', 'proxima')"];
    $valores     = [];

    if ($busqueda !== '') {
        $condiciones[] = '(p.nombre LIKE ? OR p.descripcion LIKE ?)';
        $comodin       = '%' . $busqueda . '%';
        $valores[]     = $comodin;
        $valores[]     = $comodin;
    }

    if ($tipo !== '' && array_key_exists($tipo, BEC_TIPOS)) {
        $condiciones[] = 'p.tipo = ?';
        $valores[]     = $tipo;
    }

    if ($modalidad !== '') {
        if ($modalidad === 'colegiatura') {
            $condiciones[] = 'p.monto_apoyo LIKE ?';
            $valores[]     = '%colegiatura%';
        } elseif ($modalidad === 'especie') {
            $condiciones[] = 'p.monto_apoyo LIKE ?';
            $valores[]     = '%especie%';
        } elseif ($modalidad === 'economico') {
            $condiciones[] = 'p.tipo = ?';
            $valores[]     = 'federal';
        }
    }

    $donde = 'WHERE ' . implode(' AND ', $condiciones);

    $sql = "SELECT p.*, COALESCE(c.nombre, 'Todas las carreras') AS carrera
              FROM bec_programas p
         LEFT JOIN carreras c ON c.id = p.carrera_id
              $donde
          ORDER BY FIELD(p.estado, 'activa', 'proxima'), p.id ASC";

    $con = bd()->prepare($sql);
    $con->execute($valores);

    return $con->fetchAll();
}

/** Obtiene un programa por ID junto con sus requisitos y documentos requeridos. */
function bec_obtener_programa(int $id): ?array
{
    bec_cerrar_vencidas();

    $con = bd()->prepare(
        "SELECT p.*, COALESCE(c.nombre, 'Todas las carreras') AS carrera
           FROM bec_programas p
      LEFT JOIN carreras c ON c.id = p.carrera_id
          WHERE p.id = ?"
    );
    $con->execute([$id]);
    $programa = $con->fetch();

    if (!$programa) {
        return null;
    }

    $conReq = bd()->prepare(
        'SELECT id, descripcion, obligatorio, orden
           FROM bec_requisitos
          WHERE programa_id = ?
       ORDER BY orden ASC, id ASC'
    );
    $conReq->execute([$id]);
    $programa['requisitos']       = $conReq->fetchAll();
    $programa['lista_documentos'] = bec_parsear_documentos(
        $programa['documentos_requeridos'] ?? null,
        (int) ($programa['requiere_documentos'] ?? 1)
    );

    return $programa;
}

/** Programas con convocatoria abierta hoy para postulación. */
function bec_programas_abiertos(): array
{
    bec_cerrar_vencidas();

    $filas = bd()->query(
        "SELECT id, carrera_id, nombre, tipo, promedio_minimo, fecha_cierre,
                requiere_documentos, documentos_requeridos
           FROM bec_programas
          WHERE estado = 'activa'
            AND CURDATE() BETWEEN fecha_inicio AND fecha_cierre
       ORDER BY id ASC"
    )->fetchAll();

    foreach ($filas as &$f) {
        $f['lista_documentos'] = bec_parsear_documentos(
            $f['documentos_requeridos'] ?? null,
            (int) ($f['requiere_documentos'] ?? 1)
        );
    }
    unset($f);

    return $filas;
}

/** Solicitud previa de un usuario para un programa, o null. */
function bec_solicitud_de_usuario(int $usuarioId, int $programaId): ?array
{
    $con = bd()->prepare(
        'SELECT id, folio, estado
           FROM bec_solicitudes
          WHERE usuario_id = ? AND programa_id = ?
          LIMIT 1'
    );
    $con->execute([$usuarioId, $programaId]);

    return $con->fetch() ?: null;
}

/** Registra una solicitud enviada junto con sus documentos en una transacción. */
function bec_crear_solicitud(array $d, array $docs): string
{
    $pdo = bd();
    $pdo->beginTransaction();

    try {
        $alta = $pdo->prepare(
            'INSERT INTO bec_solicitudes
                (folio, programa_id, usuario_id, carrera_id, matricula, telefono,
                 cuatrimestre, promedio_actual, motivo, estado, enviado_en)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $alta->execute([
            'TMP-' . bin2hex(random_bytes(12)),
            $d['programa_id'],
            $d['usuario_id'],
            $d['carrera_id'],
            $d['matricula'],
            $d['telefono'],
            $d['cuatrimestre'],
            $d['promedio'],
            $d['motivo'],
            'enviada',
        ]);

        $solicitudId = (int) $pdo->lastInsertId();
        $folio       = sprintf('BEC-%s-%05d', date('Y'), $solicitudId);

        $pdo->prepare('UPDATE bec_solicitudes SET folio = ? WHERE id = ?')
            ->execute([$folio, $solicitudId]);

        $altaDoc = $pdo->prepare(
            'INSERT INTO bec_documentos
                (solicitud_id, tipo_documento, nombre_guardado, tipo_mime, tamano_bytes)
             VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($docs as $doc) {
            $altaDoc->execute([
                $solicitudId,
                $doc['tipo_documento'],
                $doc['nombre_guardado'],
                $doc['tipo_mime'],
                $doc['tamano_bytes'],
            ]);
        }

        $pdo->commit();

        return $folio;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
}

/** Consulta pública por folio y correo del solicitante. */
function bec_consultar_seguimiento(string $folio, string $correo): ?array
{
    $con = bd()->prepare(
        'SELECT s.id, s.folio, s.estado, s.enviado_en, s.actualizado_en,
                p.nombre AS programa, p.monto_apoyo
           FROM bec_solicitudes s
           JOIN bec_programas p ON p.id = s.programa_id
           JOIN usuarios u      ON u.id = s.usuario_id
          WHERE s.folio = ? AND u.correo = ?
          LIMIT 1'
    );
    $con->execute([$folio, $correo]);
    $sol = $con->fetch();

    if (!$sol) {
        return null;
    }

    $sol['observaciones'] = null;
    if (in_array($sol['estado'], ['aprobada', 'rechazada'], true)) {
        $dic = bd()->prepare(
            'SELECT observaciones FROM bec_dictamenes
              WHERE solicitud_id = ? ORDER BY id DESC LIMIT 1'
        );
        $dic->execute([$sol['id']]);
        $sol['observaciones'] = $dic->fetchColumn() ?: null;
    }

    return $sol;
}

/** Lista todas las solicitudes de un alumno autenticado por su cuenta o correo. */
function bec_solicitudes_por_alumno(int $usuarioId, string $correo): array
{
    $con = bd()->prepare(
        'SELECT s.id, s.folio, s.estado, s.enviado_en, s.actualizado_en,
                p.nombre AS programa, p.monto_apoyo,
                (SELECT d.observaciones FROM bec_dictamenes d
                  WHERE d.solicitud_id = s.id ORDER BY d.id DESC LIMIT 1) AS observaciones
           FROM bec_solicitudes s
           JOIN bec_programas p ON p.id = s.programa_id
           JOIN usuarios u      ON u.id = s.usuario_id
          WHERE s.usuario_id = ? OR u.correo = ?
       ORDER BY s.id DESC'
    );
    $con->execute([$usuarioId, $correo]);

    return $con->fetchAll();
}

/* =========================================================================
   FUNCIONES DE ADMINISTRACIÓN DE CONVOCATORIAS
   ========================================================================= */

function bec_mapear_tipo_bd(string $tipoForm): string
{
    return array_key_exists($tipoForm, BEC_TIPOS) ? $tipoForm : 'academica';
}

/** Lista las convocatorias en el panel administrativo. */
function bec_listar(string $busqueda = '', string $estado = '', ?int $carreraId = null, int $pagina = 1): array
{
    bec_cerrar_vencidas();

    $condiciones = ['1 = 1'];
    $valores     = [];

    if ($busqueda !== '') {
        $condiciones[] = '(p.nombre LIKE ? OR c.nombre LIKE ?)';
        $comodin       = '%' . $busqueda . '%';
        $valores[]     = $comodin;
        $valores[]     = $comodin;
    }

    if ($carreraId !== null && $carreraId > 0) {
        $condiciones[] = '(p.carrera_id = ? OR p.carrera_id IS NULL)';
        $valores[]     = $carreraId;
    }

    if ($estado !== '' && array_key_exists($estado, BEC_ESTADOS)) {
        $condiciones[] = 'p.estado = ?';
        $valores[]     = $estado;
    }

    $donde = 'WHERE ' . implode(' AND ', $condiciones);

    $conTotal = bd()->prepare(
        "SELECT COUNT(*)
           FROM bec_programas p
      LEFT JOIN carreras c ON c.id = p.carrera_id
           $donde"
    );
    $conTotal->execute($valores);
    $total = (int) $conTotal->fetchColumn();

    $porPagina = 15;
    $offset    = max(0, ($pagina - 1) * $porPagina);

    $sql = "SELECT p.id,
                   p.nombre AS titulo,
                   COALESCE(c.nombre, 'Todas las carreras') AS carrera,
                   p.monto_apoyo AS monto,
                   p.fecha_inicio AS apertura,
                   p.fecha_cierre AS cierre,
                   p.actualizado_en,
                   p.estado,
                   p.requiere_documentos
              FROM bec_programas p
         LEFT JOIN carreras c ON c.id = p.carrera_id
              $donde
          ORDER BY p.id ASC
             LIMIT $porPagina OFFSET $offset";

    $con = bd()->prepare($sql);
    $con->execute($valores);

    return [
        'filas' => $con->fetchAll(),
        'total' => $total,
    ];
}

/** Obtiene una convocatoria para editar en el panel administrativo. */
function bec_obtener(int $id): ?array
{
    bec_cerrar_vencidas();

    $con = bd()->prepare('SELECT * FROM bec_programas WHERE id = ? LIMIT 1');
    $con->execute([$id]);
    $p = $con->fetch();

    if (!$p) {
        return null;
    }

    $conReq = bd()->prepare('SELECT descripcion FROM bec_requisitos WHERE programa_id = ? ORDER BY orden ASC, id ASC');
    $conReq->execute([$id]);
    $listaReq = $conReq->fetchAll(PDO::FETCH_COLUMN);

    $tipoClave   = array_key_exists((string) $p['tipo'], BEC_TIPOS) ? (string) $p['tipo'] : 'academica';
    $estadoClave = array_key_exists((string) $p['estado'], BEC_ESTADOS) ? (string) $p['estado'] : ((int) $p['activa'] === 1 ? 'activa' : 'borrador');
    $docsMapa    = bec_parsear_documentos($p['documentos_requeridos'] ?? null, (int) ($p['requiere_documentos'] ?? 1));

    return [
        'id'                  => (int) $p['id'],
        'carrera_id'          => $p['carrera_id'] !== null ? (int) $p['carrera_id'] : null,
        'titulo'              => $p['nombre'],
        'tipo'                => $tipoClave,
        'monto'               => $p['monto_apoyo'],
        'promedio_minimo'     => (float) $p['promedio_minimo'],
        'cupo'                => $p['cupo'] !== null ? (int) $p['cupo'] : null,
        'apertura'            => $p['fecha_inicio'],
        'cierre'              => $p['fecha_cierre'],
        'estado'              => $estadoClave,
        'requiere_documentos' => $docsMapa !== [] ? 1 : 0,
        'documentos_claves'   => array_keys($docsMapa),
        'resumen'             => $p['descripcion'],
        'requisitos'          => implode("\n", $listaReq),
    ];
}

/** Crea una nueva convocatoria y sincroniza sus requisitos y documentos requeridos. */
function bec_crear(array $datos, int $usuarioId): int
{
    $pdo = bd();
    $pdo->beginTransaction();

    try {
        $estado        = array_key_exists((string) $datos['estado'], BEC_ESTADOS) ? (string) $datos['estado'] : 'activa';
        $activa        = in_array($estado, ['activa', 'proxima'], true) ? 1 : 0;
        $clavesValidas = array_values(array_intersect(
            array_keys(BEC_CATALOGO_DOCUMENTOS),
            (array) ($datos['documentos_claves'] ?? [])
        ));
        $reqDocs  = $clavesValidas !== [] ? 1 : 0;
        $docsJson = $clavesValidas !== [] ? json_encode($clavesValidas, JSON_UNESCAPED_UNICODE) : null;

        $ins = $pdo->prepare(
            'INSERT INTO bec_programas
                (carrera_id, nombre, tipo, descripcion, monto_apoyo, promedio_minimo,
                 fecha_inicio, fecha_cierre, cupo, activa, estado, requiere_documentos,
                 documentos_requeridos, creado_por)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $datos['carrera_id'],
            $datos['titulo'],
            bec_mapear_tipo_bd((string) $datos['tipo']),
            $datos['resumen'],
            $datos['monto'],
            $datos['promedio_minimo'] ?? 8.0,
            $datos['apertura'],
            $datos['cierre'],
            $datos['cupo'] ?? null,
            $activa,
            $estado,
            $reqDocs,
            $docsJson,
            $usuarioId,
        ]);

        $programaId = (int) $pdo->lastInsertId();

        $lineas = preg_split('/\r\n|\r|\n/', (string) ($datos['requisitos'] ?? '')) ?: [];
        $insReq = $pdo->prepare(
            'INSERT INTO bec_requisitos (programa_id, descripcion, obligatorio, orden) VALUES (?, ?, 1, ?)'
        );
        $orden = 1;
        foreach ($lineas as $linea) {
            $limpia = trim(ltrim($linea, "-•* \t"));
            if ($limpia !== '') {
                $insReq->execute([$programaId, mb_substr($limpia, 0, 255), $orden++]);
            }
        }

        $pdo->commit();
        bec_cerrar_vencidas();
        return $programaId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Actualiza una convocatoria existente y sincroniza sus requisitos y documentos requeridos. */
function bec_actualizar(int $id, array $datos): bool
{
    $pdo = bd();
    $pdo->beginTransaction();

    try {
        $estado        = array_key_exists((string) $datos['estado'], BEC_ESTADOS) ? (string) $datos['estado'] : 'activa';
        $activa        = in_array($estado, ['activa', 'proxima'], true) ? 1 : 0;
        $clavesValidas = array_values(array_intersect(
            array_keys(BEC_CATALOGO_DOCUMENTOS),
            (array) ($datos['documentos_claves'] ?? [])
        ));
        $reqDocs  = $clavesValidas !== [] ? 1 : 0;
        $docsJson = $clavesValidas !== [] ? json_encode($clavesValidas, JSON_UNESCAPED_UNICODE) : null;

        $upd = $pdo->prepare(
            'UPDATE bec_programas
                SET carrera_id = ?,
                    nombre = ?,
                    tipo = ?,
                    descripcion = ?,
                    monto_apoyo = ?,
                    promedio_minimo = ?,
                    fecha_inicio = ?,
                    fecha_cierre = ?,
                    cupo = ?,
                    activa = ?,
                    estado = ?,
                    requiere_documentos = ?,
                    documentos_requeridos = ?
              WHERE id = ?'
        );
        $upd->execute([
            $datos['carrera_id'],
            $datos['titulo'],
            bec_mapear_tipo_bd((string) $datos['tipo']),
            $datos['resumen'],
            $datos['monto'],
            $datos['promedio_minimo'] ?? 8.0,
            $datos['apertura'],
            $datos['cierre'],
            $datos['cupo'] ?? null,
            $activa,
            $estado,
            $reqDocs,
            $docsJson,
            $id,
        ]);

        $pdo->prepare('DELETE FROM bec_requisitos WHERE programa_id = ?')->execute([$id]);

        $lineas = preg_split('/\r\n|\r|\n/', (string) ($datos['requisitos'] ?? '')) ?: [];
        $insReq = $pdo->prepare(
            'INSERT INTO bec_requisitos (programa_id, descripcion, obligatorio, orden) VALUES (?, ?, 1, ?)'
        );
        $orden = 1;
        foreach ($lineas as $linea) {
            $limpia = trim(ltrim($linea, "-•* \t"));
            if ($limpia !== '') {
                $insReq->execute([$id, mb_substr($limpia, 0, 255), $orden++]);
            }
        }

        $pdo->commit();
        bec_cerrar_vencidas();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Elimina una convocatoria y sus requisitos asociados. */
function bec_eliminar(int $id): bool
{
    $pdo = bd();
    $pdo->beginTransaction();

    try {
        $pdo->prepare('DELETE FROM bec_requisitos WHERE programa_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM bec_programas WHERE id = ?')->execute([$id]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function bec_historial(int $id): array
{
    return [];
}

/* =========================================================================
   FUNCIONES DE BANDEJA DEL COMITÉ Y DICTÁMENES
   ========================================================================= */

function bec_bandeja_comite(string $estado = '', ?int $carreraId = null, int $pagina = 1, int $porPagina = 15): array
{
    $condiciones = ["s.estado != 'borrador'"];
    $params      = [];

    if ($estado !== '') {
        $condiciones[] = 's.estado = ?';
        $params[]      = $estado;
    }
    if ($carreraId !== null && $carreraId > 0) {
        $condiciones[] = 's.carrera_id = ?';
        $params[]      = $carreraId;
    }

    $donde = 'WHERE ' . implode(' AND ', $condiciones);

    $conTotal = bd()->prepare(
        "SELECT COUNT(*)
           FROM bec_solicitudes s
           JOIN bec_programas p ON p.id = s.programa_id
           JOIN usuarios u ON u.id = s.usuario_id
           JOIN carreras c ON c.id = s.carrera_id
          $donde"
    );
    $conTotal->execute($params);
    $total = (int) $conTotal->fetchColumn();

    $paginas   = max(1, (int) ceil($total / $porPagina));
    $paginaAct = max(1, min($pagina, $paginas));
    $offset    = ($paginaAct - 1) * $porPagina;

    $sql = "SELECT s.id, s.folio, s.promedio_actual, s.estado,
                   p.nombre AS programa, u.nombre AS alumno, c.nombre AS carrera
              FROM bec_solicitudes s
              JOIN bec_programas p ON p.id = s.programa_id
              JOIN usuarios u ON u.id = s.usuario_id
              JOIN carreras c ON c.id = s.carrera_id
              $donde
          ORDER BY s.id DESC
             LIMIT $porPagina OFFSET $offset";

    $con = bd()->prepare($sql);
    $con->execute($params);

    return [
        'filas'   => $con->fetchAll(),
        'total'   => $total,
        'pagina'  => $paginaAct,
        'paginas' => $paginas,
    ];
}

function bec_obtener_solicitud_admin(int $id): ?array
{
    $con = bd()->prepare(
        "SELECT s.*, p.nombre AS programa, p.promedio_minimo,
                u.nombre AS alumno, u.correo, c.nombre AS carrera
           FROM bec_solicitudes s
           JOIN bec_programas p ON p.id = s.programa_id
           JOIN usuarios u ON u.id = s.usuario_id
           JOIN carreras c ON c.id = s.carrera_id
          WHERE s.id = ?"
    );
    $con->execute([$id]);
    $sol = $con->fetch();
    if (!$sol) {
        return null;
    }

    $docs = bd()->prepare("SELECT * FROM bec_documentos WHERE solicitud_id = ?");
    $docs->execute([$id]);
    $sol['documentos'] = $docs->fetchAll();

    $dic = bd()->prepare(
        "SELECT d.*, u.nombre AS revisor FROM bec_dictamenes d
         LEFT JOIN usuarios u ON u.id = d.revisor_id
         WHERE d.solicitud_id = ? ORDER BY d.id DESC"
    );
    $dic->execute([$id]);
    $sol['dictamenes'] = $dic->fetchAll();

    return $sol;
}

function bec_guardar_dictamen(int $solicitudId, int $revisorId, string $estadoPrevio, string $estadoNuevo, string $observaciones): void
{
    bd()->prepare(
        "INSERT INTO bec_dictamenes (solicitud_id, revisor_id, estado_previo, estado_nuevo, observaciones)
         VALUES (?, ?, ?, ?, ?)"
    )->execute([$solicitudId, $revisorId, $estadoPrevio, $estadoNuevo, $observaciones]);

    bd()->prepare("UPDATE bec_solicitudes SET estado = ? WHERE id = ?")
        ->execute([$estadoNuevo, $solicitudId]);
}

function bec_obtener_documento(int $id): ?array
{
    $con = bd()->prepare(
        "SELECT d.*, s.carrera_id FROM bec_documentos d
         JOIN bec_solicitudes s ON s.id = d.solicitud_id WHERE d.id = ?"
    );
    $con->execute([$id]);
    return $con->fetch() ?: null;
}