<?php
declare(strict_types=1);

/*
 * Bandeja de correos.
 * Cola de propuestas (tareas, reuniones, gestiones y prospectos) detectadas en los correos
 * del equipo. Las deja api_correos.php; nada pasa a las tablas reales hasta que una persona
 * la aprueba desde el módulo "Bandeja de correos".
 */

const TIPOS_BANDEJA = [
    'tarea'     => 'Tarea',
    'reunion'   => 'Reunión',
    'gestion'   => 'Gestión',
    'prospecto' => 'Prospecto',
];

const ESTADOS_BANDEJA = [
    'pendiente' => 'Por revisar',
    'aprobada'  => 'Aprobada',
    'rechazada' => 'Rechazada',
    'omitida'   => 'Omitida (ya existía)',
];

/** Qué hacer con la propuesta frente a lo que ya existe en el CRM. */
const ACCIONES_BANDEJA = [
    'nueva'        => 'Crear nueva',
    'complementar' => 'Avance: agregar nota',
    'actualizar'   => 'Avance: actualizar',
    'saltar'       => 'Omitir (ya está registrada)',
];

/** Tipo de registro existente al que puede apuntar una propuesta → [tabla, columna de notas, ruta, acción de la ficha, nombre]. */
const DESTINOS_BANDEJA = [
    'tarea'       => ['tareas', 'descripcion', 'tareas', 'ver', 'tarea'],
    'actividad'   => ['actividades', 'descripcion', 'actividades', 'form', 'gestión'],
    'oportunidad' => ['oportunidades', 'notas', 'oportunidades', 'ver', 'prospecto'],
];

/** Campos que una propuesta puede cambiar en el registro existente (completar una tarea se hace a mano, por la recurrencia). */
function bandeja_cambios_permitidos(string $destinoTipo): array
{
    return match ($destinoTipo) {
        'tarea'       => ['estado' => array_diff_key(ESTADOS_TAREA, ['completada' => 1]), 'vencimiento' => null, 'prioridad' => PRIORIDADES],
        'oportunidad' => ['etapa' => ETAPAS],
        default       => [],
    };
}

const CONFIANZAS_BANDEJA = [
    'alta'  => 'Alta',
    'media' => 'Media',
    'baja'  => 'Baja',
];

/** Propuestas por revisar (para el contador del menú). Devuelve 0 si la tabla aún no existe. */
function bandeja_pendientes(): int
{
    try {
        return (int)q_valor("SELECT COUNT(*) FROM bandeja_correos WHERE estado = 'pendiente'");
    } catch (PDOException $ex) {
        return 0;
    }
}

/** Identificador estable de un correo (el Message-ID, sin distinguir mayúsculas). */
function bandeja_hash_correo(string $correoId): string
{
    return sha1(mb_strtolower(trim($correoId)));
}

/** Fecha o fecha y hora en cualquier formato razonable → 'Y-m-d H:i:s' (o null si no se entiende). */
function bandeja_fecha($valor): ?string
{
    $v = trim((string)$valor);
    if ($v === '') {
        return null;
    }
    $ts = strtotime($v);
    return $ts ? date('Y-m-d H:i:s', $ts) : null;
}

/** ¿La fecha guardada trae hora (distinta de medianoche)? */
function bandeja_con_hora(?string $fecha): bool
{
    return $fecha !== null && substr($fecha, 11, 8) !== '00:00:00';
}

/** Cliente activo cuyo nombre coincide con el texto mencionado en el correo (solo si es único). */
function bandeja_cliente_sugerido(?string $texto): ?int
{
    $texto = trim((string)$texto);
    if (mb_strlen($texto) < 3) {
        return null;
    }
    $filas = q_todos('SELECT id FROM clientes WHERE activo = 1 AND nombre LIKE ? LIMIT 2', ['%' . $texto . '%']);
    return count($filas) === 1 ? (int)$filas[0]['id'] : null;
}

/** Usuario cuyo correo coincide con el buzón sugerido por la propuesta. */
function bandeja_usuario_sugerido(?string $email): ?int
{
    $email = mb_strtolower(trim((string)$email));
    if ($email === '') {
        return null;
    }
    $id = q_valor('SELECT id FROM usuarios WHERE LOWER(email) = ? AND activo = 1', [$email]);
    return $id ? (int)$id : null;
}

/** Recorta un texto a un largo máximo; vacío pasa a null. */
function bandeja_texto($valor, int $max): ?string
{
    $v = trim((string)$valor);
    return $v === '' ? null : mb_substr($v, 0, $max);
}

/** Qué registros puede continuar una propuesta de cada tipo cuando llega en la misma cadena. */
const HILO_COMPATIBLES = [
    'tarea'     => ['tarea'],
    'gestion'   => ['tarea', 'actividad', 'oportunidad'],
    'reunion'   => ['actividad'],
    'prospecto' => ['oportunidad'],
];

/**
 * Lo que ya se propuso o registró a partir de la misma cadena de correo (sin contar el propio correo).
 * @param string $referencias hashes de los mensajes anteriores, separados por espacio
 * @return array{registros: array<int, array{0:string,1:int}>, pendientes: array<int, array>} del más nuevo al más antiguo
 */
function bandeja_vinculo_hilo(?string $hiloHash, string $referencias, string $correoHash): array
{
    $registros = [];
    $pendientes = [];
    $refs = preg_split('/\s+/', $referencias, -1, PREG_SPLIT_NO_EMPTY);
    if (!$hiloHash && !$refs) {
        return ['registros' => [], 'pendientes' => []];
    }
    $condiciones = [];
    $params = [$correoHash];
    if ($hiloHash) {
        $condiciones[] = 'hilo_hash = ?';
        $params[] = $hiloHash;
    }
    if ($refs) {
        $condiciones[] = 'correo_hash IN (' . implode(', ', array_fill(0, count($refs), '?')) . ')';
        array_push($params, ...$refs);
    }
    $filas = q_todos('SELECT * FROM bandeja_correos WHERE correo_hash <> ? AND (' . implode(' OR ', $condiciones) . ') ORDER BY id DESC', $params);
    foreach ($filas as $f) {
        if ($f['estado'] === 'pendiente') {
            $pendientes[] = $f;
        }
        // Creado o actualizado al aprobar; o enlazado por la rutina (no los «posibles duplicados»)
        if ($f['estado'] === 'aprobada' && bandeja_destino($f['creado_tipo'], $f['creado_id'])) {
            $registros[] = [$f['creado_tipo'], (int)$f['creado_id']];
        } elseif ($f['accion'] !== 'nueva' && $f['estado'] !== 'rechazada' && bandeja_destino($f['destino_tipo'], $f['destino_id'])) {
            $registros[] = [$f['destino_tipo'], (int)$f['destino_id']];
        }
    }
    return ['registros' => $registros, 'pendientes' => $pendientes];
}

/** Suma a una propuesta que aún no se revisa lo que trae un correo posterior. */
function bandeja_sumar_a_pendiente(array $pendiente, array $p, ?string $fechaEvento, ?array $cambios): void
{
    $datos = [];
    $nota = trim((string)($p['detalle'] ?? ''));
    if ($nota !== '') {
        $origen = mb_substr(trim((string)($p['remitente'] ?? '')), 0, 80);
        $linea = '[' . date('d-m') . ($origen !== '' ? ' · ' . $origen : '') . '] ' . $nota;
        $datos['detalle'] = mb_substr(trim($pendiente['detalle'] . "\n" . $linea), 0, 4000);
    }
    if ($fechaEvento) {
        $datos['fecha_evento'] = $fechaEvento;
    }
    if ($cambios && $pendiente['destino_id']) {
        $previos = json_decode((string)$pendiente['cambios'], true) ?: [];
        $datos['cambios'] = json_encode(array_merge($previos, $cambios), JSON_UNESCAPED_UNICODE);
        $datos['accion'] = 'actualizar';
    }
    if ($datos) {
        actualizar('bandeja_correos', (int)$pendiente['id'], $datos);
    }
}

/**
 * Cliente, RUT y contacto de una propuesta, según (en este orden) lo que indique la rutina, un RUT
 * escrito en el correo, la dirección del remitente y el nombre mencionado. Solo cuando no hay ambigüedad.
 * @return array{cliente_id: ?int, empresa_id: ?int, contacto_id: ?int}
 */
function bandeja_identificar(array $p): array
{
    $unico = static function (array $valores): ?int {
        $v = array_values(array_unique(array_filter(array_map('intval', $valores))));
        return count($v) === 1 ? $v[0] : null;
    };
    $lista = static fn(array $v): string => implode(', ', array_fill(0, count($v), '?'));

    $cliente = (int)($p['cliente_id'] ?? 0);
    $cliente = $cliente && q_valor('SELECT 1 FROM clientes WHERE id = ?', [$cliente]) ? $cliente : null;

    // Direcciones externas: las del equipo no identifican a ningún cliente
    $propias = array_map('mb_strtolower', array_column(q_todos('SELECT email FROM usuarios'), 'email'));
    try {
        $propias = array_merge($propias, array_map('mb_strtolower', array_column(q_todos('SELECT usuario FROM correo_buzones'), 'usuario')));
    } catch (PDOException $ex) {
        // instalación sin la tabla de buzones
    }
    $emails = [];
    foreach ([$p['contacto_email'] ?? '', correo_direccion((string)($p['remitente'] ?? ''))[1]] as $email) {
        $email = mb_strtolower(trim((string)$email));
        if (strpos($email, '@') && !in_array($email, $propias, true)) {
            $emails[$email] = true;
        }
    }
    $emails = array_keys($emails);

    $contacto = null;
    $delRemitente = [];
    $clientesRemitente = [];
    if ($emails) {
        $contactos = array_column(q_todos('SELECT id FROM contactos WHERE LOWER(email) IN (' . $lista($emails) . ')', $emails), 'id');
        $contacto = $unico($contactos);
        if ($contactos) {
            $delRemitente = array_column(q_todos('SELECT empresa_id FROM contacto_empresas WHERE contacto_id IN (' . $lista($contactos) . ')', $contactos), 'empresa_id');
        }
        $delRemitente = array_merge($delRemitente, array_column(q_todos('SELECT id FROM empresas WHERE LOWER(email) IN (' . $lista($emails) . ')', $emails), 'id'));
        $clientesRemitente = array_column(q_todos('SELECT id FROM clientes WHERE LOWER(email) IN (' . $lista($emails) . ')', $emails), 'id');
    }

    // RUT escrito en el asunto o el texto
    $porRut = [];
    $texto = implode(' ', array_map(static fn($c) => (string)($p[$c] ?? ''), ['cliente_texto', 'asunto', 'detalle', 'cuerpo']));
    if (preg_match_all('/(?<![\d.])\d{1,2}\.?\d{3}\.?\d{3}\s?-\s?[\dkK](?!\w)/', $texto, $m)) {
        foreach (array_unique($m[0]) as $rut) {
            if (rut_valido($rut)) {
                $porRut = array_merge($porRut, array_column(q_todos('SELECT id FROM empresas WHERE identificacion = ?', [rut_formatear($rut)]), 'id'));
            }
        }
    }
    $empresaRut = $unico($porRut);
    $clienteDe = static fn(?int $e): ?int => $e ? ((int)q_valor('SELECT cliente_id FROM empresas WHERE id = ?', [$e]) ?: null) : null;

    if (!$cliente) {
        $cliente = $clienteDe($empresaRut);
    }
    if (!$cliente && !$empresaRut) {
        $cliente = $unico(array_merge($clientesRemitente, array_map($clienteDe, array_map('intval', $delRemitente))))
            ?? bandeja_cliente_sugerido($p['cliente_texto'] ?? null);
    }

    $sirve = static fn(?int $e): bool => $e && (!$cliente || $clienteDe($e) === $cliente);
    $empresa = $sirve($empresaRut) ? $empresaRut : $unico(array_filter(array_map('intval', $delRemitente), $sirve));
    if (!$empresa && $cliente) {
        $empresa = $unico(array_column(q_todos('SELECT id FROM empresas WHERE cliente_id = ?', [$cliente]), 'id'));
    }
    return ['cliente_id' => $cliente ?? $clienteDe($empresa), 'empresa_id' => $empresa, 'contacto_id' => $contacto];
}

/** De qué correo salió un registro, para dejarlo escrito en la tarea o gestión creada. */
function bandeja_origen(array $p): string
{
    $partes = array_filter([
        trim((string)($p['remitente'] ?? '')),
        !empty($p['asunto']) ? '«' . $p['asunto'] . '»' : '',
        !empty($p['recibido_en']) ? fecha($p['recibido_en']) : '',
    ]);
    return $partes ? 'Origen: correo de ' . implode(' · ', $partes) : '';
}

/**
 * Guarda propuestas en la cola (solo escribe en bandeja_correos). Una misma propuesta
 * (correo_id + tipo + ordinal) que llega dos veces se cuenta como duplicada.
 * @return array{nuevas: int, duplicadas: int, invalidas: array}
 */
function bandeja_guardar_propuestas(array $propuestas): array
{
    $nuevas = 0;
    $duplicadas = 0;
    $invalidas = [];
    foreach ($propuestas as $i => $p) {
        if (!is_array($p)) {
            $invalidas[] = ['posicion' => $i, 'motivo' => 'no es un objeto'];
            continue;
        }
        $tipo = (string)($p['tipo'] ?? '');
        $correoId = trim((string)($p['correo_id'] ?? ''));
        $titulo = bandeja_texto($p['titulo'] ?? '', 200);
        if (!isset(TIPOS_BANDEJA[$tipo]) || $correoId === '' || $titulo === null) {
            $invalidas[] = ['posicion' => $i, 'motivo' => 'faltan correo_id, titulo o un tipo válido'];
            continue;
        }
        $confianza = (string)($p['confianza'] ?? 'media');
        $ordinal = max(1, min(99, (int)($p['ordinal'] ?? 1)));
        $hash = bandeja_hash_correo($correoId);
        if (q_valor('SELECT 1 FROM bandeja_correos WHERE correo_hash = ? AND tipo = ? AND ordinal = ?', [$hash, $tipo, $ordinal])) {
            $duplicadas++;
            continue;
        }

        // Vínculo con lo que ya existe en el CRM (la rutina compara antes de proponer)
        $accion = (string)($p['accion'] ?? 'nueva');
        $destinoTipo = (string)($p['destino_tipo'] ?? '');
        $destinoId = (int)($p['destino_id'] ?? 0);
        $motivo = bandeja_texto($p['motivo'] ?? '', 300);
        $detalle = bandeja_texto($p['detalle'] ?? '', 2000);
        $fechaEvento = bandeja_fecha($p['fecha_evento'] ?? '');
        $distinta = !empty($p['distinta']);   // la rutina afirma que es un asunto aparte dentro de la cadena
        $cambios = null;
        $estado = 'pendiente';
        if (!isset(ACCIONES_BANDEJA[$accion])) {
            $accion = 'nueva';
        }
        $valido = $accion !== 'nueva' && bandeja_destino($destinoTipo, $destinoId);
        if (!$valido) {
            $destinoTipo = '';
            $destinoId = 0;
        }

        $vinculo = bandeja_vinculo_hilo($p['hilo_hash'] ?? null, (string)($p['referencias'] ?? ''), $hash);
        $registro = null;
        foreach ($vinculo['registros'] as $r) {
            if (in_array($r[0], HILO_COMPATIBLES[$tipo], true)) {
                $registro = $r;
                break;
            }
        }
        // Propuesta sin revisar a la que se suma: la que indique la rutina o la de la misma cadena
        $pendiente = null;
        if (!empty($p['propuesta_id'])) {
            $pendiente = q_uno("SELECT * FROM bandeja_correos WHERE id = ? AND estado = 'pendiente' AND correo_hash <> ?", [(int)$p['propuesta_id'], $hash]);
        }
        if (!$pendiente && !$distinta) {
            foreach ($vinculo['pendientes'] as $f) {
                $mismoDestino = !$valido || ($f['destino_tipo'] === $destinoTipo && (int)$f['destino_id'] === $destinoId);
                if (($f['tipo'] === $tipo || $tipo === 'gestion') && $mismoDestino) {
                    $pendiente = $f;
                    break;
                }
            }
        }
        if ($valido && is_array($p['cambios'] ?? null)) {
            $cambios = array_intersect_key($p['cambios'], bandeja_cambios_permitidos($destinoTipo)) ?: null;
        }

        if ($accion === 'saltar') {
            // «Omitir» nunca se convierte en propuesta nueva, tenga o no un registro al que apuntar
            $estado = 'omitida';
            if (!$valido && $registro) {
                [$destinoTipo, $destinoId] = $registro;
            }
        } elseif ($pendiente) {
            bandeja_sumar_a_pendiente($pendiente, $p, $fechaEvento, $cambios);
            $accion = 'saltar';
            $estado = 'omitida';
            [$destinoTipo, $destinoId, $cambios] = ['', 0, null];
            $motivo = trim('Se sumó a la propuesta pendiente «' . mb_substr((string)$pendiente['titulo'], 0, 120) . '».');
        } else {
            if (!$valido && $registro && !$distinta) {
                // Respuesta en una cadena que ya tiene su registro: es un avance, no algo nuevo
                [$destinoTipo, $destinoId] = $registro;
                $accion = 'complementar';
                $detalle = $detalle ?? $titulo;
                $motivo = bandeja_texto('Es la misma cadena de correo de este registro. ' . $motivo, 300);
                $valido = true;
            } elseif (!$valido && $accion !== 'nueva') {
                $motivo = bandeja_texto('El registro indicado no existe; se deja como propuesta nueva. ' . $motivo, 300);
                $accion = 'nueva';
            }
            if ($valido) {
                // Sin avance (nada que anotar ni cambiar) no hay nada que revisar
                $actual = bandeja_destino($destinoTipo, $destinoId);
                $efectivos = array_filter($cambios ?? [], static fn($v, $c) => (string)($actual[$c] ?? '') !== (string)$v, ARRAY_FILTER_USE_BOTH);
                if ($detalle === null && !$efectivos) {
                    $estado = 'omitida';
                    $motivo = bandeja_texto('Sin avance respecto de lo registrado. ' . $motivo, 300);
                }
            } else {
                $dup = bandeja_posible_duplicado($tipo, (string)$titulo, bandeja_texto($p['cliente_texto'] ?? '', 150));
                if ($dup) {
                    [$destinoTipo, $destinoId] = $dup;
                    $motivo = bandeja_texto('Revisar: se parece (' . $dup[2] . ' %) a un registro existente. ' . $motivo, 300);
                }
            }
        }
        $identidad = bandeja_identificar($p);
        try {
            insertar('bandeja_correos', [
                'correo_hash'       => $hash,
                'correo_ref'        => mb_substr($correoId, 0, 250),
                'ordinal'           => $ordinal,
                'tipo'              => $tipo,
                'titulo'            => $titulo,
                'detalle'           => $detalle,
                'fecha_evento'      => $fechaEvento,
                'cliente_texto'     => bandeja_texto($p['cliente_texto'] ?? '', 150),
                'contacto_nombre'   => bandeja_texto($p['contacto_nombre'] ?? '', 100),
                'contacto_email'    => bandeja_texto($p['contacto_email'] ?? '', 150),
                'responsable_email' => bandeja_texto($p['responsable_email'] ?? '', 150),
                'confianza'         => isset(CONFIANZAS_BANDEJA[$confianza]) ? $confianza : 'media',
                'remitente'         => bandeja_texto($p['remitente'] ?? '', 200),
                'asunto'            => bandeja_texto($p['asunto'] ?? '', 250),
                'recibido_en'       => bandeja_fecha($p['recibido_en'] ?? ''),
                'buzones'           => bandeja_texto($p['buzones'] ?? '', 250),
                'estado'            => $estado,
                'accion'            => $accion,
                'destino_tipo'      => $destinoTipo ?: null,
                'destino_id'        => $destinoId ?: null,
                'motivo'            => $motivo,
                'cambios'           => $cambios ? json_encode($cambios, JSON_UNESCAPED_UNICODE) : null,
                'hilo_hash'         => ($p['hilo_hash'] ?? null) ?: null,
                'cliente_id'        => $identidad['cliente_id'],
                'empresa_id'        => $identidad['empresa_id'],
                'contacto_id'       => $identidad['contacto_id'],
                'creado_en'         => ahora(),
            ]);
            $nuevas++;
        } catch (PDOException $ex) {
            // Dos envíos simultáneos de la misma propuesta: el índice único gana.
            if (!preg_match('/unique|duplicate/i', $ex->getMessage())) {
                throw $ex;
            }
            $duplicadas++;
        }
    }
    return ['nuevas' => $nuevas, 'duplicadas' => $duplicadas, 'invalidas' => $invalidas];
}


/** Texto sin tildes ni signos, en minúsculas, para comparar títulos. */
function bandeja_normalizar(string $t): string
{
    $t = mb_strtolower(trim($t));
    $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $t));
}

/** Registro existente (fila) al que apunta un destino, o null si no existe. */
function bandeja_destino(?string $tipo, $id): ?array
{
    if (!isset(DESTINOS_BANDEJA[$tipo ?? '']) || !$id) {
        return null;
    }
    return q_uno('SELECT * FROM ' . DESTINOS_BANDEJA[$tipo][0] . ' WHERE id = ?', [(int)$id]);
}

/** Título legible de un registro existente (para mostrarlo en la Bandeja). */
function bandeja_destino_titulo(array $fila): string
{
    return (string)($fila['titulo'] ?? $fila['asunto'] ?? '');
}

/**
 * Segunda línea de defensa contra duplicados, independiente de la rutina: busca una tarea, gestión
 * o prospecto parecido a una propuesta «nueva». Solo avisa; la decisión es de quien revisa.
 * @return array{0:string,1:int,2:int}|null [tipo destino, id, porcentaje de parecido]
 */
function bandeja_posible_duplicado(string $tipo, string $titulo, ?string $clienteTexto): ?array
{
    $n = bandeja_normalizar($titulo);
    if (mb_strlen($n) < 6) {
        return null;
    }
    $clienteId = bandeja_cliente_sugerido($clienteTexto);
    if ($tipo === 'tarea') {
        $filas = q_todos("SELECT id, titulo, cliente_id FROM tareas WHERE estado <> 'completada' OR completada_en >= ?", [date('Y-m-d', strtotime('-30 days'))]);
        $dest = 'tarea';
    } elseif ($tipo === 'prospecto') {
        $filas = q_todos("SELECT o.id, o.titulo, e.cliente_id FROM oportunidades o LEFT JOIN empresas e ON e.id = o.empresa_id WHERE o.etapa <> 'perdida'");
        $dest = 'oportunidad';
    } else {
        $filas = q_todos('SELECT id, asunto AS titulo, cliente_id FROM actividades WHERE fecha >= ?', [date('Y-m-d', strtotime('-60 days'))]);
        $dest = 'actividad';
    }
    $mejor = null;
    foreach ($filas as $f) {
        similar_text($n, bandeja_normalizar((string)$f['titulo']), $pct);
        $umbral = ($clienteId && (int)$f['cliente_id'] === $clienteId) ? 60 : 80;
        if ($pct >= $umbral && (!$mejor || $pct > $mejor[2])) {
            $mejor = [$dest, (int)$f['id'], (int)round($pct)];
        }
    }
    return $mejor;
}

/** Propuestas ya vistas (pendientes y de los últimos 30 días), para que la rutina no repita lo ya propuesto. */
function bandeja_resumen_para_rutina(): array
{
    return q_todos(
        "SELECT id, tipo, accion, titulo, cliente_texto, asunto, estado, destino_tipo, destino_id
         FROM bandeja_correos
         WHERE estado = 'pendiente' OR creado_en >= ? ORDER BY id DESC LIMIT 300",
        [date('Y-m-d', strtotime('-30 days'))]
    );
}

/**
 * Aplica una propuesta a un registro existente: agrega una nota fechada con el detalle del correo
 * y, si corresponde, cambia estado, vencimiento, prioridad o etapa. Una tarea solo se completa si la
 * persona que revisa lo marca ('completar'); la rutina no puede pedirlo.
 * @param array $campos ['nota' => string, 'completar' => '1', 'estado'|'vencimiento'|'prioridad'|'etapa' => valor]
 * @throws InvalidArgumentException si no hay nada que aplicar o el registro ya no existe
 */
function bandeja_aplicar_a_existente(array $propuesta, string $tipo, int $id, array $campos): string
{
    $fila = bandeja_destino($tipo, $id);
    if (!$fila) {
        throw new InvalidArgumentException('El registro existente ya no está disponible.');
    }
    [$tabla, $colNotas] = DESTINOS_BANDEJA[$tipo];
    $datos = [];
    $nota = trim((string)($campos['nota'] ?? ''));
    if ($nota !== '') {
        $origen = trim((string)($propuesta['remitente'] ?? '') . (!empty($propuesta['asunto']) ? ' · ' . $propuesta['asunto'] : ''));
        $linea = '[' . date('d-m-Y') . ' · correo' . ($origen !== '' ? ' de ' . mb_substr($origen, 0, 120) : '') . '] ' . $nota;
        $datos[$colNotas] = trim((string)($fila[$colNotas] ?? '') . "\n" . $linea);
    }
    $completar = $tipo === 'tarea' && ($campos['completar'] ?? '') === '1' && $fila['estado'] !== 'completada';
    foreach (bandeja_cambios_permitidos($tipo) as $campo => $opciones) {
        if ($completar && $campo === 'estado') {
            continue;
        }
        $v = trim((string)($campos[$campo] ?? ''));
        if ($v === '') {
            continue;
        }
        if ($campo === 'vencimiento') {
            $v = substr((string)bandeja_fecha($v), 0, 10);
            if ($v === '') {
                continue;
            }
        } elseif (!isset($opciones[$v])) {
            continue;
        }
        if ((string)($fila[$campo] ?? '') !== $v) {
            $datos[$campo] = $v;
        }
    }
    if (!$datos && !$completar) {
        throw new InvalidArgumentException('No hay nada que aplicar: escriba una nota o elija algún cambio.');
    }
    if (array_key_exists('actualizado_en', $fila)) {
        $datos['actualizado_en'] = ahora();
    }
    $siguiente = null;
    if ($completar) {
        $siguiente = completar_tarea($fila); // antes de anotar: la tarea recurrente siguiente no copia la nota
    }
    if ($datos) {
        actualizar($tabla, $id, $datos);
    }
    return ($completar ? 'Tarea completada' . ($siguiente ? ' (se creó la siguiente)' : '') . ': ' : 'Registro existente actualizado: ')
        . bandeja_destino_titulo($fila);
}
