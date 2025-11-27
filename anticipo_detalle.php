<?php
// anticipo_detalle.php (modificado para edición tras rechazo + OCR + reenvío a Jefatura + acciones de jefe en estado 2 + ficha de depósito finanzas en estado 1)
declare(strict_types=1);
session_start();
if (empty($_SESSION['active'])) { header('Location: ../index.php'); exit; }
header('Content-Type: text/html; charset=UTF-8');

$idSesion = (int)($_SESSION['id_usuario'] ?? 0);
$idRep    = (int)($_GET['id'] ?? 0);
if ($idRep <= 0) { header('Location: index.php'); exit; }

require_once dirname(__DIR__) . '/conexion.php';
$conexion->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

/* ---------- FOTO (perfil de la sesión; opcional) ---------- */
$avatarDefault = '/Connect/assets/images/avatar.png';
$avatarUrl     = $_SESSION['foto'] ?? null;

// polyfill por si tu PHP < 8
if (!function_exists('str_starts_with')) {
  function str_starts_with($haystack, $needle) { return substr($haystack,0,strlen($needle))===$needle; }
}

if (!$avatarUrl) {
  $stmt = $conexion->prepare("SELECT foto FROM usuarios WHERE id_usuario = ? LIMIT 1");
  $stmt->execute([$idSesion]);
  if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $f = trim((string)$row['foto']);
    if ($f !== '') {
      if (preg_match('#^https?://#i', $f) || str_starts_with($f,'/')) {
        $avatarUrl = $f;
      } else {
        $UPLOAD_BASE_URL = '/Connect/uploads/';
        $fs = rtrim($_SERVER['DOCUMENT_ROOT'],'/') . $UPLOAD_BASE_URL . ltrim($f,'/');
        $avatarUrl = is_file($fs) ? ($UPLOAD_BASE_URL . ltrim($f,'/')) : $avatarDefault;
      }
    }
  }
}
if (!$avatarUrl) $avatarUrl = $avatarDefault;

/* ========= Helpers ========= */
function money_to_float(string $v): float {
  $v = preg_replace('/[^\d,.\-]/', '', $v);
  if (strpos($v, ',') !== false && strpos($v, '.') !== false) {
    $v = str_replace(',', '', $v);
  } elseif (strpos($v, ',') !== false) {
    $v = str_replace(',', '.', $v);
  }
  return round((float)$v, 2);
}

function abs_url($u){
  $u = trim((string)$u);
  if ($u === '') return '';
  if (preg_match('#^https?://#i', $u)) return $u;   // ya absoluta

  // Normaliza a ruta absoluta que SIEMPRE cuelgue de /Connect
  $u = '/'.ltrim($u, '/');                          // asegura que empieza con /
  if (strpos($u, '/Connect/') !== 0) {               // si no empieza con /Connect/
    $u = '/Connect' . $u;                            // antepone /Connect
  }
  return $u;
}

/* ========= 1) Cargar encabezado del reporte ========= */
$sql = "
  SELECT
    r.id_reporte,
    r.id_usuario,
    r.id_empresa,
    r.fecha_creacion,
    DATE_FORMAT(r.fecha_inicio, '%d/%m/%Y') AS fecha_inicio_fmt,
    DATE_FORMAT(r.fecha_fin,   '%d/%m/%Y') AS fecha_fin_fmt,
    r.fecha_inicio,
    r.fecha_fin,
    r.lugar,
    r.cliente,
    r.total,
    r.final,
    r.gastado,
    r.extra,
    r.id_estado_anticipo,
    r.observaciones,
    COALESCE(e.empresa,'') AS empresa,
    CONCAT(u.nombre,' ',u.apaterno) AS solicitante,
    u.jefe_dir,
    CASE 
      WHEN r.final IS NOT NULL AND r.final <> 0 THEN r.final
      ELSE CAST(REPLACE(REPLACE(REPLACE(r.total,' ',''),',','.'), '..','.') AS DECIMAL(12,2))
    END AS monto_num
  FROM reporte r
  LEFT JOIN empresa e ON e.id_empresa = r.id_empresa
  LEFT JOIN usuarios u ON u.id_usuario = r.id_usuario
  WHERE r.id_reporte = :id
  LIMIT 1
";
$st = $conexion->prepare($sql);
$st->execute([':id'=>$idRep]);
$rep = $st->fetch(PDO::FETCH_ASSOC);

if (!$rep) { http_response_code(404); echo "Reporte no encontrado."; exit; }

$fechaCreacionFmt = !empty($rep['fecha_creacion']) ? date('d/m/Y H:i', strtotime($rep['fecha_creacion'])) : '—';

/* ========= 2) Seguridad: dueño, jefe directo o finanzas ========= */
$esDueno    = ((int)$rep['id_usuario'] === $idSesion);
$esJefe     = ((int)$rep['jefe_dir']   === $idSesion);
$idRol      = (int)($_SESSION['id_rol'] ?? 0);
$ROLES_FINANZAS = [9]; // Ajusta según tu catálogo
$esFinanzas = in_array($idRol, $ROLES_FINANZAS, true);

$estadoActual = (int)$rep['id_estado_anticipo'];

// Si no tiene permisos, no puede ver
if (!$esDueno && !$esJefe && !$esFinanzas) { http_response_code(403); echo "No autorizado."; exit; }

/* ========= 2.1) Datos bancarios empresa (fallback para devoluciones) ========= */
$datosBanco = [
  'beneficiario' => 'Trophe S.A. de C.V.',
  'banco'        => 'BBVA',
  'cuenta'       => '0000000000',
  'clabe'        => '012345678901234567',
  'referencia'   => 'Folio #'.$rep['id_reporte'].' Devolución de viáticos'
];
try {
  $qb = $conexion->prepare("
    SELECT beneficiario, banco, cuenta, clabe, referencia
    FROM empresa_bancos
    WHERE id_empresa = ? AND (activo = 1 OR preferente = 1)
    ORDER BY preferente DESC, id_banco ASC
    LIMIT 1
  ");
  $qb->execute([(int)$rep['id_empresa']]);
  if ($rowB = $qb->fetch(PDO::FETCH_ASSOC)) {
    foreach (['beneficiario','banco','cuenta','clabe','referencia'] as $k) {
      if (!empty($rowB[$k])) $datosBanco[$k] = $rowB[$k];
    }
  }
} catch (Throwable $e) {}

/* ========= 2.2) Datos bancarios del empleado (para depósito de anticipo, estado=1) ========= */
$bankUser = [
  'beneficiario' => (string)$rep['solicitante'],
  'banco'  => '',
  'cuenta' => '',
  'clabe'  => '',
  'tarjeta'=> '',
  'referencia_sugerida' => 'Folio #'.((int)$rep['id_reporte']).' · Anticipo '.(string)$rep['solicitante']
];
try {
  $su = $conexion->prepare("SELECT * FROM usuarios WHERE id_usuario = ? LIMIT 1");
  $su->execute([(int)$rep['id_usuario']]);
  $urow = $su->fetch(PDO::FETCH_ASSOC);
  if ($urow) {
    $bankUser['banco']  = $urow['banco']  ?? ($urow['banco_nomina'] ?? ($urow['banco1'] ?? $bankUser['banco']));
    $bankUser['cuenta'] = $urow['cuenta'] ?? ($urow['no_cuenta'] ?? ($urow['num_cuenta'] ?? $bankUser['cuenta']));
    $bankUser['clabe']  = $urow['clabe']  ?? ($urow['clabe_interbancaria'] ?? $bankUser['clabe']);
    $bankUser['tarjeta']= $urow['tarjeta']?? ($urow['num_tarjeta'] ?? $bankUser['tarjeta']);
  }
  // Si existe tabla usuarios_bancos, tomar preferente
  $hasUB = false;
  try {
    $chk = $conexion->query("SHOW TABLES LIKE 'usuarios_bancos'");
    $hasUB = $chk && $chk->rowCount()>0;
  } catch (Throwable $e) {}
  if ($hasUB) {
    $qb = $conexion->prepare("SELECT * FROM usuarios_bancos WHERE id_usuario = ? ORDER BY preferente DESC, id_banco ASC LIMIT 1");
    $qb->execute([(int)$rep['id_usuario']]);
    if ($rowB = $qb->fetch(PDO::FETCH_ASSOC)) {
      $bankUser['beneficiario'] = $rowB['beneficiario'] ?? $bankUser['beneficiario'];
      $bankUser['banco']  = $rowB['banco'] ?? ($rowB['nombre_banco'] ?? $bankUser['banco']);
      $bankUser['cuenta'] = $rowB['cuenta'] ?? ($rowB['no_cuenta'] ?? $bankUser['cuenta']);
      $bankUser['clabe']  = $rowB['clabe'] ?? ($rowB['clabe_interbancaria'] ?? $bankUser['clabe']);
      $bankUser['tarjeta']= $rowB['tarjeta'] ?? ($rowB['num_tarjeta'] ?? $bankUser['tarjeta']);
      if (!empty($rowB['referencia'])) $bankUser['referencia_sugerida'] = $rowB['referencia'];
    }
  }
} catch (Throwable $e) {}

/* ========= 3) Desglose de tipos de gasto ========= */
$sqlDet = "
  SELECT rt.id_tipo_gasto, tg.tipo_gasto, rt.monto
  FROM reporte_tipos rt
  LEFT JOIN tipo_gasto tg ON tg.id_tipo_gasto = rt.id_tipo_gasto
  WHERE rt.id_reporte = :id
  ORDER BY tg.tipo_gasto ASC
";
$sd = $conexion->prepare($sqlDet);
$sd->execute([':id'=>$idRep]);
$gastos = $sd->fetchAll(PDO::FETCH_ASSOC);

/* ========= 3.1) Comprobantes / facturas del reporte ========= */
$sqlFact = "
  SELECT 
    gf.id_gastos_facturas,
    gf.id_tipo_gasto,
    tg.tipo_gasto,
    gf.fecha_factura,
    gf.concepto,
    gf.proveedor,
    gf.subtotal,
    gf.iva,
    gf.total,
    gf.factura
  FROM gastos_facturas gf
  LEFT JOIN tipo_gasto tg ON tg.id_tipo_gasto = gf.id_tipo_gasto
  WHERE gf.id_reporte = :id
  ORDER BY gf.fecha_factura DESC, gf.id_gastos_facturas DESC
";
$sf = $conexion->prepare($sqlFact);
$sf->execute([':id' => $idRep]);
$facturas = $sf->fetchAll(PDO::FETCH_ASSOC);

/* ===== Pre-cálculo global de diferencia (para decidir quién paga en estado 9) ===== */
$anticipoOriginal_9 = money_to_float((string)$rep['total']);
$comprobado_9 = 0.0;

if (!empty($facturas)) {
  foreach ($facturas as $fx) { $comprobado_9 += (float)($fx['total'] ?? 0); }
}
if ($comprobado_9 <= 0) {
  $gastado_9 = (float)($rep['gastado'] ?? 0);
  $extra_9   = (float)($rep['extra'] ?? 0);
  $comprobado_9 = $gastado_9 + $extra_9;
}
if ($comprobado_9 <= 0 && (float)$rep['final'] > 0) {
  $comprobado_9 = (float)$rep['final'];
}

$dif_9    = round($anticipoOriginal_9 - $comprobado_9, 2);
$difAbs_9 = abs($dif_9);

$debeEmpleado_9 = ($dif_9 > 0); // Colaborador devuelve a la empresa
$debeEmpresa_9  = ($dif_9 < 0); // Empresa reembolsa al colaborador

/* ========= 3.2) Catálogo de tipos para el editor (si rechazado y soy dueño) ========= */
$tiposAll = [];
if ($estadoActual === 8 && $esDueno) {
  $stTipos = $conexion->query("SELECT id_tipo_gasto, tipo_gasto FROM tipo_gasto ORDER BY tipo_gasto ASC");
  $tiposAll = $stTipos->fetchAll(PDO::FETCH_ASSOC);
}

/* ========= 4) Utilidades ========= */
function money_mx($n){ return number_format((float)$n, 2, '.', ','); }
function estado_badge(int $id, bool $withIcon=true, bool $pillLG=false): string {
  $mapTxt = [
    1 => 'Aprobado',
    2 => 'En revisión',
    3 => 'Rechazado',
    4 => 'Comprobado',
    5 => 'Comprobación en Revisión (Jefatura)',
    6 => 'Comprobación en Revisión (Finanzas)',
    7 => 'Comprobación Aprobada',
    8 => 'Comprobación Rechazada',
    9 => 'Pendiente de depósito', 
    10 => 'Cerrado'
  ];
  $mapCls = [
    1 => 'success', 2 => 'info', 3 => 'danger', 4 => 'secondary',
    5 => 'warning', 6 => 'primary', 7 => 'success', 8 => 'danger',9 => 'warning', 10 => 'success'
  ];
  $mapIco = [
    1 => 'check-circle', 2 => 'clock', 3 => 'x-circle', 4 => 'file-text',
    5 => 'user-check', 6 => 'briefcase', 7 => 'check-circle', 8 => 'x-octagon',9 => 'credit-card', 10 => 'check'
  ];
  $txt = $mapTxt[$id] ?? ('Estado '.$id);
  $cls = 'badge badge-'.($mapCls[$id] ?? 'light').($pillLG ? ' badge-pill-lg' : '');
  $ico = $withIcon && isset($mapIco[$id]) ? '<i class="feather icon-'.htmlspecialchars($mapIco[$id]).'"></i> ' : '';
  return '<span class="'.htmlspecialchars($cls).'">'.$ico.htmlspecialchars($txt).'</span>';
}
function is_img($url){ return (bool)preg_match('/\.(jpe?g|png|gif|webp)$/i', (string)$url); }
function is_pdf($url){ return (bool)preg_match('/\.pdf($|\?)/i', (string)$url); }
function e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/* ========= 5) Avatar del solicitante ========= */
$avatarDefault = '/Connect/assets/images/avatar.png';
$sqlAv = "SELECT foto FROM usuarios WHERE id_usuario = ? LIMIT 1";
$sa = $conexion->prepare($sqlAv);
$sa->execute([$rep['id_usuario']]);
$f = $sa->fetchColumn();
if (!$f) { $foto = $avatarDefault; }
else {
  if (preg_match('#^https?://#i',$f) || substr($f,0,1)==='/') $foto=$f;
  else $foto = '/Connect/uploads/'.ltrim($f,'/');
}

// Helper para escapar (por si no existe 'e')
if (!function_exists('e')) {
  function e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}

// 3) Merge de bancos (no sobrescribir $datosBanco)
$empresaId = (int)($rep['id_empresa'] ?? 0);
$bancosPorEmpresa = [
  1 => ['beneficiario'=>'Trophe Ingredientes SA de CV','banco'=>'Afirme','cuenta'=>'105174519','clabe'=>'062580001051745198'],
  2 => ['beneficiario'=>'Trophe SA de CV','banco'=>'Afirme','cuenta'=>'105174527','clabe'=>'062580001051745279'],
];
$defaultsEmpresa = $bancosPorEmpresa[$empresaId] ?? [];
foreach (['beneficiario','banco','cuenta','clabe','referencia'] as $k) {
  if (empty($datosBanco[$k]) && !empty($defaultsEmpresa[$k])) {
    $datosBanco[$k] = $defaultsEmpresa[$k];
  }
}
function render_observaciones_html(string $obs): string {
  $obs = trim($obs);
  if ($obs === '') return '';

  $lines = preg_split('/\R/', $obs); // separa por saltos de línea
  $out   = '';

  foreach ($lines as $line) {

    // ¿La línea trae "Archivo: algo"?
    if (preg_match('/Archivo:\s*(\S+)/', $line, $m)) {
      $fileRaw = $m[1];                        // ej. /Connect/uploads/depositos/rep10_...
      $url     = abs_url($fileRaw);            // normalizamos a /Connect/...

      // Texto sin la ruta larga
      $textoBase = preg_replace('/Archivo:\s*\S+/', 'Archivo:', $line);
      $textoBase = e($textoBase);

      $thumb = '';
      if ($url) {
        if (is_img($url)) {
          // Miniatura si es imagen
          $thumb = '<a href="'.e($url).'" target="_blank" rel="noopener">
                      <img src="'.e($url).'" class="file-thumb" alt="comprobante">
                    </a>';
        } elseif (is_pdf($url)) {
          // Botón si es PDF
          $thumb = '<a href="'.e($url).'" target="_blank" rel="noopener"
                      class="btn btn-sm btn-outline-secondary btn-pill">
                      <i class="feather icon-file-text"></i> Ver PDF
                    </a>';
        } else {
          // Link simple para cualquier otra cosa
          $thumb = '<a href="'.e($url).'" target="_blank" rel="noopener">'.e($url).'</a>';
        }
      }

      $out .= '<div>'.$textoBase.' '.$thumb.'</div>';

    } else {
      // Líneas normales -> solo texto
      $out .= '<div>'.nl2br(e($line)).'</div>';
    }
  }

  return $out;
}
?>
<!doctype html>
<html lang="es">
<head>
  <title>Viáticos | Detalle folio #<?= (int)$rep['id_reporte'] ?></title>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=0, minimal-ui">
  <meta http-equiv="X-UA-Compatible" content="IE=edge" />
  <meta name="description" content="Detalle de anticipo de viáticos">
  <meta name="keywords" content="viaticos, anticipo, reporte">
  <meta name="author" content="Phoenixcoded" />
  <link rel="icon" href="assets/images/favicon.ico" type="image/x-icon">
  <link rel="stylesheet" href="assets/css/style.css">
  <style>
    .card-soft {border:0;border-radius:1rem;box-shadow:0 10px 28px rgba(0,0,0,.07);}
    .avatar-lg{width:72px;height:72px;border-radius:50%;object-fit:cover;border:2px solid #f0f2f5}
    .subtle{color:#6c757d}
    .kv{display:flex; justify-content:space-between; padding:.5rem 0; border-bottom:1px dashed #eef1f4}
    .kv:last-child{border-bottom:0}
    .kv .k{color:#6c757d}
    .table-clean th{font-weight:600; color:#6c757d; text-transform:uppercase; font-size:.78rem}
    .table-clean td{vertical-align:middle}
    .btn-pill{border-radius:999px}
    .note{background:#f7f9fb; border-radius:.8rem; padding:1rem}
    .badge-pill-lg{border-radius:999px;padding:.45rem 1rem;font-size:.95rem;font-weight:600}
    .file-thumb{width:72px;height:72px;object-fit:cover;border-radius:.5rem;border:1px solid #e5e7eb}
    .file-pill{border-radius:999px;padding:.2rem .6rem;background:#f3f5f7;border:1px solid #e9ecef}
    .bank-kv{display:flex;gap:.5rem;align-items:center;margin:.25rem 0}
    .bank-k{min-width:140px;color:#6c757d}
    .badge-info-soft{display:inline-block;border-radius:999px;padding:.2rem .6rem;background:#eef6ff;border:1px solid #cfe1ff;color:#0b5cff;font-weight:600}
    .badge-warn-soft{display:inline-block;border-radius:999px;padding:.2rem .6rem;background:#fff7ed;border:1px solid #fdba74;color:#9a3412;font-weight:600}
    .badge-ok-soft{display:inline-block;border-radius:999px;padding:.2rem .6rem;background:#ecfdf5;border:1px solid #6ee7b7;color:#065f46;font-weight:600}

    /* ====== OCR / Acción overlay ====== */
    .ocr-scope{ position:relative; }
    .ocr-scope.is-ocring, .ocr-scope.is-acting{ opacity:.85; }
    .ocr-overlay{
      position:absolute; inset:0;
      display:flex; flex-direction:column; align-items:center; justify-content:center;
      background:rgba(255,255,255,.85);
      border-radius:.8rem; border:1px dashed #dfe3e7;
      text-align:center; padding:1rem; z-index:10;
    }
    .ocr-spinner{
      width:40px;height:40px;border-radius:50%;
      border:3px solid #c7d2fe; border-top-color:#4f46e5;
      animation:spin 1s linear infinite; margin-bottom:.75rem;
    }
    @keyframes spin{to{transform:rotate(360deg)}}
    .ocr-progress{ width:80%; height:6px; background:#eef2ff; border-radius:999px; overflow:hidden; margin:.5rem auto 0; }
    .ocr-bar{ height:100%; width:0%; background:#4f46e5; transition:width .2s ease; }

    /* Flash para nueva fila */
    .row-flash{ animation: flashRow 2s ease-out; }
    @keyframes flashRow{
      0%{ background:#fff3cd; }
      100%{ background:transparent; }
    }
    .print-area{padding:1rem;border:1px dashed #e5e7eb;border-radius:.8rem;background:#fff}
    @media print{
      .no-print{display:none !important;}
      .print-area{border:0;box-shadow:none;}
      body{background:#fff;}
    }
  </style>
</head>
<body>
  <!-- Preloader -->
  <div class="loader-bg"><div class="loader-track"><div class="loader-fill"></div></div></div>

  <!-- Nav -->
  <?php include "assets/nav.php" ?>

  <!-- Main -->
  <div class="pcoded-main-container">
    <div class="pcoded-content">

      <!-- Encabezado -->
      <div class="page-header">
        <div class="page-block">
          <div class="row align-items-center">
            <div class="col-md-12">
              <div class="page-header-title">
                <h5 class="m-b-10">Anticipo de Viáticos</h5>
              </div>
              <ul class="breadcrumb">
                <li class="breadcrumb-item"><a href="javascript:history.back()"><i class="feather icon-arrow-left"></i> Volver</a></li>
                <li class="breadcrumb-item">Folio</li>
                <li class="breadcrumb-item"><a href="#!">#<?= (int)$rep['id_reporte'] ?></a></li>
              </ul>
            </div>
          </div>
        </div>
      </div>

      <!-- Header del reporte -->
      <div class="card card-soft mb-3">
        <div class="card-body">
          <div class="d-flex align-items-center flex-wrap">
            <img class="avatar-lg mr-3 mb-3 mb-md-0" src="<?= e($foto) ?>" alt="avatar">
            <div class="mr-auto">
              <div class="h5 mb-1 mb-md-0">
                Folio #<?= (int)$rep['id_reporte'] ?>
              </div>
              <div class="small subtle">
                Solicitante: <strong><?= htmlspecialchars($rep['solicitante']) ?></strong> &middot;
                Empresa: <strong><?= htmlspecialchars($rep['empresa']) ?></strong>
              </div>
              <div class="small subtle">
                Creado: <strong><?= $fechaCreacionFmt ?></strong>
              </div>
            </div>

            <div class="btn-toolbar" role="toolbar" aria-label="Toolbar">
              <?php if ($esJefe && $estadoActual === 2): ?>
                <div class="btn-group">
                  <button class="btn btn-success btn-pill" data-action="cambiar" data-estado="1"><i class="feather icon-check-circle"></i> Aprobar</button>
                  <button class="btn btn-danger btn-pill" data-action="cambiar" data-estado="3"><i class="feather icon-x-circle"></i> Rechazar</button>
                </div>
              <?php endif; ?>

              <?php if ($esJefe && $estadoActual === 5): ?>
                <div class="btn-group">
                  <button class="btn btn-primary btn-pill" data-action="cambiar" data-estado="6">
                    <i class="feather icon-briefcase"></i> Aprobar Comprobación
                  </button>
                </div>
                <button class="btn btn-danger btn-pill" data-action="cambiar" data-estado="8">
                      <i class="feather icon-x-octagon"></i> Rechazar comprobación
                    </button>
              <?php endif; ?>

              <?php if ($esFinanzas && $estadoActual === 6): ?>
                  <div class="btn-group">
                    <!-- antes: data-estado="7" -->
                    <button class="btn btn-success btn-pill" data-action="cambiar" data-estado="9">
                      <i class="feather icon-check-circle"></i> Aprobar (Pendiente de depósito)
                    </button>
                    <button class="btn btn-danger btn-pill" data-action="cambiar" data-estado="8">
                      <i class="feather icon-x-octagon"></i> Rechazar comprobación
                    </button>
                  </div>
                <?php endif; ?>
                
                <?php if ($estadoActual === 9 && ( ($esFinanzas && $debeEmpresa_9) || ($esDueno && $debeEmpleado_9) )): ?>
                  <div class="btn-group">
                    <button class="btn btn-primary btn-pill" data-action="cambiar" data-estado="10">
                      <i class="feather icon-credit-card"></i> Marcar depósito realizado
                    </button>
                  </div>
                <?php endif; ?>

            </div>
          </div>
        </div>
      </div>

      <!-- Info + Totales -->
      <div class="row">
        <div class="col-lg-6">
          <div class="card card-soft">
            <div class="card-body">
              <h6 class="mb-3">Información del viaje</h6>
              <div class="kv"><span class="k">Fecha de viaje</span><span class="v"><strong><?= htmlspecialchars($rep['fecha_inicio_fmt']) ?></strong></span></div>
              <div class="kv"><span class="k">Fecha de regreso</span><span class="v"><strong><?= htmlspecialchars($rep['fecha_fin_fmt']) ?></strong></span></div>
              <div class="kv"><span class="k">Lugar</span><span class="v"><?= htmlspecialchars($rep['lugar']) ?: '—' ?></span></div>
              <div class="kv"><span class="k">Cliente</span><span class="v"><?= htmlspecialchars($rep['cliente']) ?: '—' ?></span></div>
            </div>
          </div>
        </div>
        <div class="col-lg-6">
          <div class="card card-soft">
            <div class="card-body">
              <h6 class="mb-3">Totales</h6>
              <div class="kv"><span class="k">Monto solicitado</span>
                <span class="v">$<?= money_mx($rep['total']) ?> MXN</span>
              </div>
              <?php if (!empty($rep['final']) && (float)$rep['final']>0): ?>
              <div class="kv"><span class="k">Monto Gastado</span>
                <span class="v"><strong>$<?= money_mx($rep['final']) ?> MXN</strong></span>
              </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>

<?php if ($estadoActual === 1 && $esFinanzas): ?>
  <!-- Vista Finanzas: ficha de depósito -->
  <div class="card card-soft mt-3">
    <div class="card-body">
      <div class="d-flex align-items-center justify-content-between">
        <h6 class="mb-0">Depósito del anticipo (Finanzas)</h6>
        <div class="no-print">
          <button class="btn btn-light btn-pill" id="btnPrint"><i class="feather icon-printer"></i> Imprimir ficha</button>
        </div>
      </div>

      <div class="print-area mt-3">
        <div class="bank-kv"><span class="bank-k">Beneficiario</span><span><strong><?= e($bankUser['beneficiario']) ?></strong></span></div>
        <div class="bank-kv"><span class="bank-k">Banco</span><span><?= $bankUser['banco'] ? e($bankUser['banco']) : '—' ?></span> <?php if ($bankUser['banco']): ?><button class="btn btn-sm btn-outline-secondary btn-pill copy-btn no-print" data-copy="<?= e($bankUser['banco']) ?>">Copiar</button><?php endif; ?></div>
        <div class="bank-kv"><span class="bank-k">Cuenta</span><span><?= $bankUser['cuenta'] ? '<code>'.e($bankUser['cuenta']).'</code>' : '—' ?></span> <?php if ($bankUser['cuenta']): ?><button class="btn btn-sm btn-outline-secondary btn-pill copy-btn no-print" data-copy="<?= e($bankUser['cuenta']) ?>">Copiar</button><?php endif; ?></div>
        <div class="bank-kv"><span class="bank-k">CLABE</span><span><?= $bankUser['clabe'] ? '<code>'.e($bankUser['clabe']).'</code>' : '—' ?></span> <?php if ($bankUser['clabe']): ?><button class="btn btn-sm btn-outline-secondary btn-pill copy-btn no-print" data-copy="<?= e($bankUser['clabe']) ?>">Copiar</button><?php endif; ?></div>
        <div class="bank-kv"><span class="bank-k">Tarjeta (si aplica)</span><span><?= $bankUser['tarjeta'] ? '<code>'.e($bankUser['tarjeta']).'</code>' : '—' ?></span> <?php if ($bankUser['tarjeta']): ?><button class="btn btn-sm btn-outline-secondary btn-pill copy-btn no-print" data-copy="<?= e($bankUser['tarjeta']) ?>">Copiar</button><?php endif; ?></div>
        <div class="bank-kv"><span class="bank-k">Referencia sugerida</span><span><?= e($bankUser['referencia_sugerida']) ?></span> <button class="btn btn-sm btn-outline-secondary btn-pill copy-btn no-print" data-copy="<?= e($bankUser['referencia_sugerida']) ?>">Copiar</button></div>
        <hr>
        <div class="bank-kv"><span class="bank-k">Monto a depositar</span><span><strong>$<?= money_mx($rep['total']) ?> MXN</strong></span> <button class="btn btn-sm btn-outline-secondary btn-pill copy-btn no-print" data-copy="<?= money_mx($rep['total']) ?> MXN">Copiar monto</button></div>
      </div>

      <div class="note mt-3">
        Si algún dato bancario no aparece, solicita al empleado su CLABE/Cuenta y actualiza su expediente. Esta ficha es imprimible y sirve como orden de pago interna.
      </div>

      <div class="mt-3 no-print">
        <form id="formDeposito" action="php/anticipo_registrar_deposito.php" method="post" class="row">
          <input type="hidden" name="id_reporte" value="<?= (int)$rep['id_reporte'] ?>">
          <div class="form-group col-md-3">
            <label>Fecha de depósito</label>
            <input type="date" name="fecha_pago" class="form-control" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="form-group col-md-3">
            <label>Monto depositado</label>
            <input type="number" name="monto" step="0.01" min="0" class="form-control" value="<?= number_format(money_to_float((string)$rep['total']), 2, '.', '') ?>" required>
          </div>
          <div class="form-group col-md-6">
            <label>Referencia / Folio bancario</label>
            <input type="text" name="referencia" class="form-control" placeholder="ABC123 / SPEI XYZ" maxlength="80">
          </div>
          <div class="form-group col-md-12">
            <label>Notas internas (se guardan en Observaciones)</label>
            <textarea name="notas" class="form-control" rows="2" placeholder="Comentarios, autorización, etc." maxlength="400"></textarea>
          </div>
          <div class="form-group col-md-12 d-flex justify-content-end">
            <button type="submit" class="btn btn-primary btn-pill"><i class="feather icon-save"></i> Registrar Depósito </button>
          </div>
        </form>
      </div>
    </div>
  </div>
<?php endif; ?>
<?php
/* ===== Estado 9: instrucciones de depósito/reembolso según rol ===== */
if (in_array($estadoActual, [1, 9, 5, 6], true)) {

  // -- Cálculo de anticipo/comprobado/diferencia (reutiliza tu propia lógica / fallback)
  $anticipoOriginal = money_to_float((string)$rep['total']);

  // Suma de totales de facturas
  $comprobado = 0.0;
  if (!empty($facturas)) {
    foreach ($facturas as $fx) { $comprobado += (float)($fx['total'] ?? 0); }
  }
  // Fallbacks: (gastado+extra) o final
  if ($comprobado <= 0) {
    $gastado = (float)($rep['gastado'] ?? 0);
    $extra   = (float)($rep['extra'] ?? 0);
    $comprobado = $gastado + $extra;
  }
  if ($comprobado <= 0 && (float)$rep['final'] > 0) {
    $comprobado = (float)$rep['final'];
  }

  $dif    = round($anticipoOriginal - $comprobado, 2);
  $difAbs = abs($dif);

  // ====== 1) DUEÑO: le toca devolver (dif > 0) ======
  if ($esDueno && $dif > 0) { ?>
    <div class="card card-soft mt-3">
  <div class="card-body">
    <div class="d-flex align-items-center justify-content-between">
      <h6 class="mb-0">Depósito a empresa (Trophe)</h6>
      <span class="badge-warn-soft">Debes devolver</span>
    </div>

    <div class="kv mt-3">
      <span class="k">Monto a devolver</span>
      <span class="v"><strong>$<?= money_mx($difAbs) ?> MXN</strong></span>
    </div>

    <div class="note mt-3">
      Realiza un depósito/transferencia a la siguiente cuenta y comparte tu comprobante con Finanzas.
    </div>

    <div class="print-area mt-3">
      <div class="bank-kv">
        <span class="bank-k">Beneficiario</span>
        <span><strong><?= e($datosBanco['beneficiario']) ?></strong></span>
      </div>
      <div class="bank-kv">
        <span class="bank-k">Banco</span>
        <span><?= e($datosBanco['banco']) ?></span>
      </div>
      <div class="bank-kv">
        <span class="bank-k">Cuenta</span>
        <span><code><?= e($datosBanco['cuenta']) ?></code></span>
      </div>
      <div class="bank-kv">
        <span class="bank-k">CLABE</span>
        <span><code><?= e($datosBanco['clabe']) ?></code></span>
      </div>
      <div class="bank-kv">
        <span class="bank-k">Referencia</span>
        <span>Folio #<?= (int)$rep['id_reporte'] ?> · Devolución viáticos</span>
      </div>
      <hr>
      <div class="bank-kv">
        <span class="bank-k">Monto</span>
        <span><strong>$<?= money_mx($difAbs) ?> MXN</strong></span>
      </div>
    </div>

    <div class="no-print mt-2">
     <!-- <button class="btn btn-light btn-pill" onclick="window.print()">
        <i class="feather icon-printer"></i> Imprimir ficha
      </button>-->
    </div>
  </div>
</div>
  <?php }

  // ====== 2) FINANZAS: nos toca reembolsar (dif < 0) ======
  if ($esFinanzas && $dif < 0) {
    // Beneficiario = empleado
    $benef = $bankUser['beneficiario'] ?: $rep['solicitante'];
    $ref   = $bankUser['referencia_sugerida'] ?: ('Folio #'.((int)$rep['id_reporte']).' · Reembolso viáticos'); ?>
    <div class="card card-soft mt-3">
      <div class="card-body">
        <div class="d-flex align-items-center justify-content-between">
          <h6 class="mb-0">Reembolso al empleado</h6>
          <span class="badge-ok-soft">Pendiente de depósito</span>
        </div>

        <div class="kv mt-3">
          <span class="k">Beneficiario</span>
          <span class="v"><strong><?= e($benef) ?></strong></span>
        </div>
        <div class="kv">
          <span class="k">Referencia sugerida</span>
          <span class="v"><?= e($ref) ?></span>
        </div>
        <div class="kv">
          <span class="k">Monto a depositar</span>
          <span class="v"><strong>$<?= money_mx($difAbs) ?> MXN</strong></span>
        </div>

        <div class="note mt-3">
          Usa el botón “Marcar depósito realizado” cuando hayas completado la transferencia.
        </div>
      </div>
    </div>
  <?php }

  // (Opcional) Si Finanzas ve dif>0, puedes mostrar una nota de “En espera del depósito del empleado”.
  if ($esFinanzas && $dif > 0) { ?>
    <div class="card card-soft mt-3">
      <div class="card-body">
        <div class="d-flex align-items-center justify-content-between">
          <h6 class="mb-0">Estado del folio</h6>
          <span class="badge-warn-soft">En espera del depósito del empleado</span>
        </div>
        <div class="kv mt-3"><span class="k">Monto por devolver</span><span class="v"><strong>$<?= money_mx($difAbs) ?> MXN</strong></span></div>
        <div class="note mt-2">Una vez que el colaborador entregue su comprobante, procede al cierre del caso.</div>
      </div>
    </div>
  <?php }
}
?>

      <!-- Desglose tipos de gasto -->
      <div class="card card-soft mt-3">
        <div class="card-body">
          <h6 class="mb-3">Desglose por tipo de gasto</h6>
          <?php if (!$gastos): ?>
            <div class="note">No hay tipos de gasto registrados en este folio.</div>
          <?php else: ?>
          <div class="table-responsive">
            <table class="table table-clean">
              <thead>
                <tr>
                  <th>Tipo de gasto</th>
                  <th style="width:160px" class="text-right">Monto</th>
                </tr>
              </thead>
              <tbody>
                <?php $suma = 0; foreach ($gastos as $g): $suma += (float)$g['monto']; ?>
                <tr>
                  <td><?= htmlspecialchars($g['tipo_gasto'] ?: ('ID '.$g['id_tipo_gasto'])) ?></td>
                  <td class="text-right">$<?= money_mx($g['monto']) ?> MXN</td>
                </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot>
                <tr>
                  <th class="text-right">Total</th>
                  <th class="text-right">$<?= money_mx($suma) ?> MXN</th>
                </tr>
              </tfoot>
            </table>
          </div>
          <?php endif; ?>
        </div>
      </div>

<?php if (in_array($estadoActual, [5,6], true)): ?>
  <div class="card card-soft mt-3">
    <div class="card-body">
      <h6 class="mb-3">
        Comprobantes cargados
        <span id="facturasCount" class="file-pill ml-2"><?= count($facturas) ?> archivo(s)</span>
      </h6>

      <?php if (!$facturas): ?>
        <div class="note">No hay comprobantes cargados para este folio.</div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-clean">
            <thead>
              <tr>
                <th>Archivo</th>
                <th>Tipo</th>
                <th>Fecha</th>
                <th>Concepto</th>
                <th>Proveedor</th>
                <th class="text-right" style="width:120px">Subtotal</th>
                <th class="text-right" style="width:120px">IVA</th>
                <th class="text-right" style="width:140px">Total</th>
                <th style="width:110px"></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($facturas as $f): 
                $url = abs_url($f['factura'] ?? '');
                $isI = $url && is_img($url);
                $isP = $url && is_pdf($url);
                $tipo = $f['tipo_gasto'] ?: ('ID '.$f['id_tipo_gasto']);
              ?>
              <tr>
                <td>
                  <?php if ($isI): ?>
                    <a href="<?= e($url) ?>" target="_blank" rel="noopener">
                      <img src="<?= e($url) ?>" class="file-thumb" alt="comprobante">
                    </a>
                  <?php elseif ($isP): ?>
                    <a href="<?= e($url) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary btn-pill">
                      <i class="feather icon-file-text"></i> PDF
                    </a>
                  <?php else: ?>
                    <span class="text-muted">—</span>
                  <?php endif; ?>
                </td>
                <td><?= e($tipo) ?></td>
                <td><?= $f['fecha_factura'] ? date('d/m/Y', strtotime($f['fecha_factura'])) : '—' ?></td>
                <td><?= e($f['concepto'] ?: '—') ?></td>
                <td><?= e($f['proveedor'] ?: '—') ?></td>
                <td class="text-right">$<?= money_mx($f['subtotal'] ?: 0) ?> MXN</td>
                <td class="text-right">$<?= money_mx($f['iva'] ?: 0) ?> MXN</td>
                <td class="text-right"><strong>$<?= money_mx($f['total'] ?: 0) ?> MXN</strong></td>
                <td class="text-right">
                  <?php if ($url): ?>
                    <a class="btn btn-sm btn-primary btn-pill" href="<?= e($url) ?>" target="_blank" rel="noopener">Abrir</a>
                  <?php else: ?>
                    <span class="text-muted">Sin archivo</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <?php
/* ===== Card de pre-cálculo de saldo (estado 6 para Finanzas o Dueño) ===== */
if ($estadoActual === 6 && ($esFinanzas || $esDueno)) {

  // 1) Anticipo original
  $anticipoOriginal = money_to_float((string)$rep['total']);

  // 2) Monto comprobado: sumamos los totales de los comprobantes cargados
  $comprobado = 0.0;
  if (!empty($facturas)) {
    foreach ($facturas as $fx) {
      $comprobado += (float)($fx['total'] ?? 0);
    }
  }

  // Fallback si no hay facturas pero ya existe un final capturado
  if ($comprobado <= 0 && (float)$rep['final'] > 0) {
    $comprobado = (float)$rep['final'];
  }

  // 3) Diferencia y etiquetas
  $dif    = round($anticipoOriginal - $comprobado, 2);
  $difAbs = abs($dif);

  $esPropietarioVista = $esDueno;
  $nomSol = e($rep['solicitante']);

  if (abs($dif) < 0.01) {
    $badgeText = 'Saldo en ceros';
    $badgeCls  = 'badge-info-soft';
    $sufijoDif = ' (saldo 0)';
  } elseif ($dif > 0) {
    // Solicitó más de lo comprobado -> debe devolver
    $badgeText = $esPropietarioVista ? 'Debes devolver' : "$nomSol debe devolver";
    $badgeCls  = 'badge-warn-soft';
    $sufijoDif = $esPropietarioVista ? ' (a devolver por ti)' : " (a devolver por $nomSol)";
  } else {
    // Comprobó más de lo solicitado -> se le devuelve al usuario
    $badgeText = $esPropietarioVista ? 'Se te debe devolver' : "Se le debe devolver a $nomSol";
    $badgeCls  = 'badge-ok-soft';
    $sufijoDif = $esPropietarioVista ? ' (a reembolsarte)' : " (a reembolsar a $nomSol)";
  }
  ?>
  <div class="card card-soft mt-3">
    <div class="card-body">
      <div class="d-flex align-items-center justify-content-between">
        <h6 class="mb-0">Pre-cálculo de saldo (Revisión de Finanzas)</h6>
        <span class="<?= $badgeCls ?>"><?= $badgeText ?></span>
      </div>

      <div class="kv mt-3">
        <span class="k">Monto solicitado</span>
        <span class="v"><strong>$<?= money_mx($anticipoOriginal) ?> MXN</strong></span>
      </div>
      <div class="kv">
        <span class="k">Comprobado</span>
        <span class="v"><strong>$<?= money_mx($comprobado) ?> MXN</strong></span>
      </div>
      <div class="kv">
        <span class="k">Diferencia</span>
        <span class="v"><strong>$<?= money_mx($difAbs) ?> MXN</strong><?= $sufijoDif ?></span>
      </div>

      <?php if ($dif > 0): ?>
        <div class="note mt-3">
          <?php if ($esPropietarioVista): ?>
            De acuerdo con lo cargado, <strong>deberás devolver</strong> la diferencia por
            <strong>$<?= money_mx($difAbs) ?> MXN</strong>.
          <?php else: ?>
            De acuerdo con lo cargado, <strong><?= $nomSol ?></strong> deberá devolver
            <strong>$<?= money_mx($difAbs) ?> MXN</strong>.
          <?php endif; ?>
          <div class="small subtle mt-2">Nota: este es un cálculo preliminar para apoyo de la revisión. La confirmación ocurre al aprobar la comprobación.</div>
        </div>
      <?php elseif ($dif < 0): ?>
        <div class="note mt-3">
          <?php if ($esPropietarioVista): ?>
            De acuerdo con lo cargado, <strong>se te debe devolver</strong>
            <strong>$<?= money_mx($difAbs) ?> MXN</strong>.
          <?php else: ?>
            De acuerdo con lo cargado, <strong>se le debe devolver a <?= $nomSol ?></strong>
            <strong>$<?= money_mx($difAbs) ?> MXN</strong>.
          <?php endif; ?>
          <div class="small subtle mt-2">Nota: este es un cálculo preliminar; el reembolso se gestiona tras la aprobación.</div>
        </div>
      <?php else: ?>
        <div class="note mt-3">
          No hay movimientos pendientes: <strong>saldo $0.00 MXN</strong>.
        </div>
      <?php endif; ?>
    </div>
  </div>
<?php } ?>
    </div>
  </div>
<?php endif; ?>

<?php if ($estadoActual === 8): ?>
  <?php if ($esDueno): ?>
    <!-- Al solicitante: editor completo + reenvío -->
    <div class="card card-soft mt-3">
      <div class="card-body">
        <div class="d-flex align-items-center justify-content-between">
          <h6 class="mb-0">Comprobación rechazada</h6>
          <span class="badge badge-danger badge-pill-lg"><i class="feather icon-x-octagon"></i> Rechazada por Finanzas</span>
        </div>
        <?php if (trim((string)$rep['observaciones']) !== ''): ?>
          <div class="card card-soft mt-3">
            <div class="card-body">
              <h6 class="mb-2">Observaciones</h6>
              <div class="note">
                <?= render_observaciones_html((string)$rep['observaciones']) ?>
              </div>
            </div>
          </div>
        <?php endif; ?>

      </div>
    </div>

    <!-- Formulario para agregar comprobante (con OCR) -->
    <div class="card card-soft mt-3">
      <div class="card-body">
        <h6 class="mb-3">Agregar comprobante</h6>
        <form id="form-add-fact" class="ocr-scope" action="php/anticipo_factura_upsert.php" method="post" enctype="multipart/form-data">
          <input type="hidden" name="id_reporte" value="<?= (int)$rep['id_reporte'] ?>">

          <div class="form-row">
            <div class="form-group col-md-4">
              <label>Tipo de gasto *</label>
              <select name="id_tipo_gasto" class="form-control" required>
                <option value="">— Selecciona —</option>
                <?php foreach ($tiposAll as $t): ?>
                  <option value="<?= (int)$t['id_tipo_gasto'] ?>"><?= e($t['tipo_gasto']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group col-md-4">
              <label>Fecha</label>
              <input type="date" name="fecha_factura" class="form-control">
            </div>
            <div class="form-group col-md-4">
              <label>Archivo (imagen o PDF) *</label>
              <input type="file" name="factura" accept=".jpg,.jpeg,.png,.gif,.webp,.pdf" class="form-control" required>
            </div>
          </div>

          <div class="form-group">
            <label>Proveedor</label>
            <input type="text" name="proveedor" class="form-control" maxlength="150" placeholder="Nombre del proveedor">
          </div>
          <div class="form-group">
            <label>Concepto</label>
            <input type="text" name="concepto" class="form-control" maxlength="200" placeholder="Descripción breve del gasto">
          </div>

          <div class="form-row">
            <div class="form-group col-md-4">
              <label>Subtotal</label>
              <input type="number" name="subtotal" step="0.01" min="0" class="form-control calc-add" placeholder="0.00">
            </div>
            <div class="form-group col-md-4">
              <label>IVA</label>
              <input type="number" name="iva" step="0.01" min="0" class="form-control calc-add" placeholder="0.00">
            </div>
            <div class="form-group col-md-4">
              <label>Total</label>
              <input type="number" name="total" step="0.01" min="0" class="form-control" placeholder="0.00">
            </div>
          </div>

          <div class="d-flex justify-content-between">
            <small class="text-muted">Tip: al subir el archivo intentaremos rellenar los campos automáticamente con OCR.</small>
            <button type="submit" id="btnAddFactSubmit" class="btn btn-success btn-pill">
              <i class="feather icon-plus-circle"></i> Agregar
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Lista editable de comprobantes existentes -->
    <div class="card card-soft mt-3">
      <div class="card-body">
        <div class="d-flex align-items-center justify-content-between">
          <h6 class="mb-3 mb-0">Tus comprobantes</h6>
          <span id="facturasCount" class="file-pill"><?= count($facturas) ?> archivo(s)</span>
        </div>

        <div id="editableListContainer">
          <?php if (!$facturas): ?>
            <div id="noFactsNote" class="note">No tienes comprobantes aún. Usa el formulario de arriba para agregarlos.</div>
          <?php else: ?>
            <div class="table-responsive">
              <table id="facturasEditableTable" class="table table-clean">
                <thead>
                  <tr>
                    <th style="width:80px">Archivo</th>
                    <th>Tipo</th>
                    <th>Fecha</th>
                    <th>Concepto</th>
                    <th>Proveedor</th>
                    <th class="text-right" style="width:120px">Subtotal</th>
                    <th class="text-right" style="width:120px">IVA</th>
                    <th class="text-right" style="width:140px">Total</th>
                    <th style="width:180px"></th>
                  </tr>
                </thead>
                <tbody id="facturasEditableTbody">
                  <?php foreach ($facturas as $f): 
                    $url  = abs_url($f['factura'] ?? '');
                    $isI  = $url && is_img($url);
                    $isP  = $url && is_pdf($url);
                    $fechaVal = $f['fecha_factura'] ? date('Y-m-d', strtotime($f['fecha_factura'])) : '';
                  ?>
                  <tr>
                    <td>
                      <?php if ($isI): ?>
                        <a href="<?= e($url) ?>" target="_blank" rel="noopener">
                          <img src="<?= e($url) ?>" class="file-thumb" alt="comprobante">
                        </a>
                      <?php elseif ($isP): ?>
                        <a href="<?= e($url) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary btn-pill">
                          <i class="feather icon-file-text"></i> PDF
                        </a>
                      <?php else: ?>
                        <span class="text-muted">—</span>
                      <?php endif; ?>
                    </td>
                    <td colspan="8">
                      <form class="row align-items-end form-edit-fact ocr-scope" action="php/anticipo_factura_upsert.php" method="post" enctype="multipart/form-data">
                        <input type="hidden" name="id_reporte" value="<?= (int)$rep['id_reporte'] ?>">
                        <input type="hidden" name="id_gastos_facturas" value="<?= (int)$f['id_gastos_facturas'] ?>">

                        <div class="col-md-3 mb-2">
                          <label class="small text-muted mb-1">Tipo de gasto</label>
                          <select class="form-control" name="id_tipo_gasto" required>
                            <?php foreach ($tiposAll as $t): ?>
                              <option value="<?= (int)$t['id_tipo_gasto'] ?>" <?= ((int)$f['id_tipo_gasto'] === (int)$t['id_tipo_gasto'])?'selected':'' ?>>
                                <?= e($t['tipo_gasto']) ?>
                              </option>
                            <?php endforeach; ?>
                          </select>
                        </div>
                        <div class="col-md-2 mb-2">
                          <label class="small text-muted mb-1">Fecha</label>
                          <input type="date" class="form-control" name="fecha_factura" value="<?= e($fechaVal) ?>">
                        </div>
                        <div class="col-md-7 mb-2">
                          <label class="small text-muted mb-1">Proveedor</label>
                          <input type="text" class="form-control" name="proveedor" value="<?= e($f['proveedor'] ?: '') ?>" maxlength="150">
                        </div>
                        <div class="col-md-12 mb-2">
                          <label class="small text-muted mb-1">Concepto</label>
                          <input type="text" class="form-control" name="concepto" value="<?= e($f['concepto'] ?: '') ?>" maxlength="200">
                        </div>

                        <div class="col-md-2 mb-2">
                          <label class="small text-muted mb-1">Subtotal</label>
                          <input type="number" step="0.01" min="0" class="form-control calc-row" name="subtotal" value="<?= e(number_format((float)($f['subtotal'] ?? 0), 2, '.', '')) ?>">
                        </div>
                        <div class="col-md-2 mb-2">
                          <label class="small text-muted mb-1">IVA</label>
                          <input type="number" step="0.01" min="0" class="form-control calc-row" name="iva" value="<?= e(number_format((float)($f['iva'] ?? 0), 2, '.', '')) ?>">
                        </div>
                        <div class="col-md-2 mb-2">
                          <label class="small text-muted mb-1">Total</label>
                          <input type="number" step="0.01" min="0" class="form-control" name="total" value="<?= e(number_format((float)($f['total'] ?? 0), 2, '.', '')) ?>">
                        </div>
                        <div class="col-md-4 mb-2">
                          <label class="small text-muted mb-1">Reemplazar archivo (opcional)</label>
                          <input type="file" class="form-control" name="factura" accept=".jpg,.jpeg,.png,.gif,.webp,.pdf">
                        </div>
                        <div class="col-md-2 mb-2">
                          <button type="submit" class="btn btn-success btn-pill w-100"><i class="feather icon-save"></i> Guardar</button>
                        </div>
                        <div class="col-md-2 mb-2">
                          <button type="button" class="btn btn-outline-danger btn-pill w-100 btn-del-fact" data-id="<?= (int)$f['id_gastos_facturas'] ?>">
                            <i class="feather icon-trash-2"></i> Eliminar
                          </button>
                        </div>
                      </form>
                    </td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Reenviar a Jefatura -->
    <div class="card card-soft mt-3">
      <div class="card-body d-flex align-items-center justify-content-between">
        <div>
          <h6 class="mb-1">Reenviar a aprobación</h6>
          <div class="subtle">Cuando termines tus correcciones, envía la comprobación a tu jefe para revisión.</div>
        </div>
        <button id="btnReenviarJefatura" class="btn btn-primary btn-pill">
          <i class="feather icon-send"></i> Enviar nuevamente a aprobación
        </button>
      </div>
    </div>
  <?php else: ?>
    <!-- Jefe / Finanzas: informativo -->
    <div class="card card-soft mt-3">
      <div class="card-body">
        <div class="d-flex align-items-center justify-content-between">
          <h6 class="mb-0">Comprobación rechazada</h6>
          <span class="badge badge-danger badge-pill-lg"><i class="feather icon-x-octagon"></i> Rechazada</span>
        </div>
        <?php if (trim((string)$rep['observaciones']) !== ''): ?>
          <div class="note mt-3">
            <div class="mb-1"><strong>Motivo:</strong></div>
            <div><?= nl2br(e($rep['observaciones'])) ?></div>
          </div>
        <?php endif; ?>

        <h6 class="mt-3 mb-3">Comprobantes cargados (solo informativo)</h6>
        <?php if (!$facturas): ?>
          <div class="note">No hay comprobantes cargados para este folio.</div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-clean">
              <thead>
                <tr>
                  <th>Archivo</th>
                  <th>Tipo</th>
                  <th>Fecha</th>
                  <th>Concepto</th>
                  <th>Proveedor</th>
                  <th class="text-right" style="width:120px">Subtotal</th>
                  <th class="text-right" style="width:120px">IVA</th>
                  <th class="text-right" style="width:140px">Total</th>
                  <th style="width:110px"></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($facturas as $f): 
                  $url  = abs_url($f['factura'] ?? '');
                  $isI  = $url && is_img($url);
                  $isP  = $url && is_pdf($url);
                  $tipo = $f['tipo_gasto'] ?: ('ID '.$f['id_tipo_gasto']);
                ?>
                <tr>
                  <td>
                    <?php if ($isI): ?>
                      <a href="<?= e($url) ?>" target="_blank" rel="noopener">
                        <img src="<?= e($url) ?>" class="file-thumb" alt="comprobante">
                      </a>
                    <?php elseif ($isP): ?>
                      <a href="<?= e($url) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary btn-pill">
                        <i class="feather icon-file-text"></i> PDF
                      </a>
                    <?php else: ?>
                      <span class="text-muted">—</span>
                    <?php endif; ?>
                  </td>
                  <td><?= e($tipo) ?></td>
                  <td><?= $f['fecha_factura'] ? date('d/m/Y', strtotime($f['fecha_factura'])) : '—' ?></td>
                  <td><?= e($f['concepto'] ?: '—') ?></td>
                  <td><?= e($f['proveedor'] ?: '—') ?></td>
                  <td class="text-right">$<?= money_mx($f['subtotal'] ?: 0) ?> MXN</td>
                  <td class="text-right">$<?= money_mx($f['iva'] ?: 0) ?> MXN</td>
                  <td class="text-right"><strong>$<?= money_mx($f['total'] ?: 0) ?> MXN</strong></td>
                  <td class="text-right">
                    <?php if ($url): ?>
                      <a class="btn btn-sm btn-primary btn-pill" href="<?= e($url) ?>" target="_blank" rel="noopener">Abrir</a>
                    <?php else: ?>
                      <span class="text-muted">Sin archivo</span>
                    <?php endif; ?>
                  </td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
<?php endif; ?>

<?php
// Card de saldo post-aprobación
if ($estadoActual === 7) {
  $anticipoOriginal = money_to_float((string)$rep['total']);
  $gastado          = (float)($rep['gastado'] ?? 0);
  $extra            = (float)($rep['extra'] ?? 0);
  $comprobado       = $gastado + $extra;
  if ($comprobado <= 0 && (float)$rep['final'] > 0) {
    $comprobado = (float)$rep['final'];
  }
  $dif   = round($anticipoOriginal - $comprobado, 2);
  $difAbs = abs($dif);

  $esPropietarioVista = $esDueno;
  $nomSol = e($rep['solicitante']);

  if (abs($dif) < 0.01) {
    $badgeText = 'Saldo en ceros';
    $badgeCls  = 'badge-info-soft';
  } elseif ($dif > 0) {
    $badgeText = $esPropietarioVista ? 'Debes devolver' : "$nomSol debe devolver";
    $badgeCls  = 'badge-warn-soft';
  } else {
    $badgeText = $esPropietarioVista ? 'Recibirás reembolso' : "Se reembolsará a $nomSol";
    $badgeCls  = 'badge-ok-soft';
  }

  if (abs($dif) < 0.01) {
    $sufijoDif = ' (saldo 0)';
  } elseif ($dif > 0) {
    $sufijoDif = $esPropietarioVista ? ' (a devolver)' : " (a devolver por $nomSol)";
  } else {
    $sufijoDif = $esPropietarioVista ? ' (a reembolsar)' : " (a reembolsar a $nomSol)";
  }
?>
  <div class="card card-soft mt-3">
    <div class="card-body">
      <div class="d-flex align-items-center justify-content-between">
        <h6 class="mb-0">Resultado de la comprobación</h6>
        <span class="<?= $badgeCls ?>"><?= $badgeText ?></span>
      </div>

      <div class="kv mt-3"><span class="k">Anticipo</span><span class="v"><strong>$<?= money_mx($anticipoOriginal) ?> MXN</strong></span></div>
      <div class="kv"><span class="k">Comprobado</span><span class="v"><strong>$<?= money_mx($comprobado) ?> MXN</strong></span></div>
      <div class="kv"><span class="k">Diferencia</span>
        <span class="v">
          <strong>$<?= money_mx($difAbs) ?> MXN</strong><?= $sufijoDif ?>
        </span>
      </div>

      <?php if ($dif > 0): ?>
        <div class="note mt-3">
          <?php if ($esPropietarioVista): ?>
            <div class="mb-2">Por favor realiza el depósito por <strong>$<?= money_mx($difAbs) ?> MXN</strong> a la siguiente cuenta y comparte tu comprobante a Finanzas.</div>
          <?php else: ?>
            <div class="mb-2"><strong><?= $nomSol ?></strong> debe realizar el depósito por <strong>$<?= money_mx($difAbs) ?> MXN</strong> a la siguiente cuenta y enviar su comprobante a Finanzas.</div>
          <?php endif; ?>

          <div class="bank-kv"><span class="bank-k">Beneficiario</span><span class="bank-v"><strong><?= e($datosBanco['beneficiario']) ?></strong></span></div>
          <div class="bank-kv"><span class="bank-k">Banco</span><span class="bank-v"><?= e($datosBanco['banco']) ?></span></div>
          <div class="bank-kv"><span class="bank-k">Cuenta</span><span class="bank-v"><code><?= e($datosBanco['cuenta']) ?></code></span></div>
          <div class="bank-kv"><span class="bank-k">CLABE</span><span class="bank-v"><code><?= e($datosBanco['clabe']) ?></code></span></div>
          <div class="bank-kv"><span class="bank-k">Referencia</span><span class="bank-v">Folio #<?= (int)$rep['id_reporte'] ?> · Devolución viáticos</span></div>
        </div>

      <?php elseif ($dif < 0): ?>
        <div class="note mt-3">
          <?php if ($esPropietarioVista): ?>
            Finanzas se pondrá en contacto contigo para coordinar el reembolso por <strong>$<?= money_mx($difAbs) ?> MXN</strong>. Mantente pendiente de tu correo.
          <?php else: ?>
            Finanzas se pondrá en contacto con <strong><?= $nomSol ?></strong> para coordinar el reembolso por <strong>$<?= money_mx($difAbs) ?> MXN</strong>.
          <?php endif; ?>
        </div>

      <?php else: ?>
        <div class="note mt-3">
          <?php if ($esPropietarioVista): ?>
            No hay movimientos pendientes: tu saldo quedó en <strong>$0.00 MXN</strong>.
          <?php else: ?>
            No hay movimientos pendientes para <strong><?= $nomSol ?></strong>: saldo <strong>$0.00 MXN</strong>.
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
<?php } ?>

      <!-- Observaciones (siempre que existan) -->
      <?php if (trim((string)$rep['observaciones']) !== ''): ?>
      <div class="card card-soft mt-3">
        <div class="card-body">
          <h6 class="mb-2">Observaciones</h6>
          <div class="note"><?= nl2br(htmlspecialchars($rep['observaciones'])) ?></div>
        </div>
      </div>
      <?php endif; ?>

    </div>
  </div>

<div class="modal fade" id="depositModal" tabindex="-1" role="dialog" aria-labelledby="depositModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document">
    <form id="formDepoProof" class="modal-content" enctype="multipart/form-data">
      <div class="modal-header">
        <h6 class="modal-title" id="depositModalLabel">Marcar depósito realizado</h6>
        <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body">

        <div class="alert alert-light mb-3" role="alert" style="border:1px solid #e9ecef">
          <div class="d-flex">
            <i class="feather icon-info mr-2" aria-hidden="true"></i>
            <div>
              <div class="font-weight-bold mb-1">Comprobante</div>
              Puedes continuar sin adjuntar el archivo. Si lo tienes a la mano, súbelo para dejar constancia.
            </div>
          </div>
        </div>

        <div class="form-group">
          <label class="mb-1">Archivo del comprobante</label>
          <input type="file" name="comprobante" class="form-control" accept=".jpg,.jpeg,.png,.gif,.webp,.pdf">
          <small class="text-muted">Formatos permitidos: JPG, PNG, GIF, WEBP o PDF.</small>
        </div>

        <div class="form-group mb-0">
          <label class="mb-1">Referencia / Folio bancario (opcional)</label>
          <input type="text" name="referencia" class="form-control" maxlength="100" placeholder="ABC123 / SPEI XYZ">
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light btn-pill" data-dismiss="modal">Cancelar</button>
        <button type="submit" class="btn btn-primary btn-pill">
          <span class="spinner-border spinner-border-sm mr-1 d-none" id="depoProofSpinner"></span>
          Guardar y marcar como realizado
        </button>
      </div>
    </form>
  </div>
</div>

  <script>
    // Exponer algunos datos al JS
    const REPORTE_ID = <?= (int)$rep['id_reporte'] ?>;
    const ESTADO_ACTUAL = <?= (int)$estadoActual ?>;
    <?php if ($estadoActual === 8 && $esDueno): ?>
    const TIPOS_GASTO = <?= json_encode(array_map(fn($x)=>['id'=>(int)$x['id_tipo_gasto'],'txt'=>$x['tipo_gasto']], $tiposAll), JSON_UNESCAPED_UNICODE) ?>;
    <?php else: ?>
    const TIPOS_GASTO = [];
    <?php endif; ?>
  </script>

  <!-- JS base -->
  <script src="assets/js/vendor-all.min.js"></script>
  <script src="assets/js/plugins/bootstrap.min.js"></script>
  <script src="assets/js/ripple.js"></script>
  <script src="assets/js/pcoded.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

  <!-- OCR libs -->
  <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.14.305/pdf.min.js"></script>
  <script>
    if (window.pdfjsLib) {
      pdfjsLib.GlobalWorkerOptions.workerSrc = "https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.14.305/pdf.worker.min.js";
    }
  </script>
  <script src="https://cdn.jsdelivr.net/npm/tesseract.js@2/dist/tesseract.min.js"></script>

<?php if ($esDueno || $esFinanzas || $esJefe): ?>
<script>
const ACTION_TITLES = {
  1: 'Aprobar anticipo',
  3: 'Rechazar anticipo',
  6: 'Enviar a Finanzas',
  8: 'Rechazar comprobación',
  9: 'Aprobar (Pendiente de depósito)',
  10:'Depósito realizado'
};
const SUCCESS_HINT = {
  1: 'Anticipo aprobado',
  3: 'Anticipo rechazado',
  6: 'Enviado a Finanzas',
  8: 'Comprobación rechazada',
  9: 'Comprobación aprobada (pendiente de depósito)',
  10:'Depósito registrado'
};

let pendingEstado = null; // usado para estado 10

document.querySelectorAll('[data-action="cambiar"]').forEach((btn) => {
  btn.addEventListener('click', async () => {
    const estado = parseInt(btn.getAttribute('data-estado'), 10);

    // === Caso especial: estado 10 -> abrir modal para adjuntar comprobante ===
    if (estado === 10) {
      pendingEstado = 10;
      // abrir modal bootstrap
      $('#depositModal').modal('show');
      return;
    }

    // === Flujo normal para el resto de estados ===
    const conf = await Swal.fire({
      icon: 'question',
      title: ACTION_TITLES[estado] || 'Cambiar estado',
      text: '¿Confirmas la acción para este folio?',
      showCancelButton: true,
      confirmButtonText: 'Sí, continuar',
      cancelButtonText: 'Cancelar'
    });
    if (!conf.isConfirmed) return;

    const originalHTML = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm mr-1" role="status" aria-hidden="true"></span> Procesando...';

    try {
      const fd = new FormData();
      fd.append('id', String(REPORTE_ID));
      fd.append('estado', String(estado));

      const r = await fetch('php/anticipo_cambiar_estado.php', { method: 'POST', body: fd });
      const isJSON = r.headers.get('content-type')?.includes('application/json');
      const js = isJSON ? await r.json() : { ok: false, msg: 'Respuesta no válida del servidor.' };

      if (r.status === 401) {
        await Swal.fire('Sesión expirada', 'Vuelve a iniciar sesión e inténtalo de nuevo.', 'warning');
        return;
      }

      if (js.ok) {
        const hint = SUCCESS_HINT[estado] || 'Estado actualizado';
        await Swal.fire('Hecho', hint, 'success');
        location.reload();
      } else {
        await Swal.fire('Error', js.msg || 'No fue posible actualizar.', 'error');
      }
    } catch (e) {
      await Swal.fire('Error', 'Fallo de red o servidor. Intenta nuevamente.', 'error');
    } finally {
      btn.disabled = false;
      btn.innerHTML = originalHTML;
    }
  });
});

// === Submit del modal: empaquetar archivo + datos y cambiar a estado 10 ===
// === Submit del modal: empaquetar archivo + datos y cambiar a estado 10 ===
const formDepoProof = document.getElementById('formDepoProof');
if (formDepoProof) {
  formDepoProof.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    if (pendingEstado !== 10) return;

    const spinner  = document.getElementById('depoProofSpinner');
    const submitBtn= formDepoProof.querySelector('button[type="submit"]');
    const fileInput= formDepoProof.querySelector('input[name="comprobante"]');
    const refInput = formDepoProof.querySelector('input[name="referencia"]');

    submitBtn.disabled = true;
    spinner.classList.remove('d-none');

    try {
      const fd = new FormData();
      fd.append('id', String(REPORTE_ID));
      fd.append('estado', '10'); // Marcar depósito realizado
      if (fileInput?.files?.length) {
        fd.append('comprobante', fileInput.files[0]); // opcional
      }
      if (refInput?.value) fd.append('referencia', refInput.value.trim());

      const r  = await fetch('php/anticipo_cambiar_estado.php', { method: 'POST', body: fd });
      const js = await r.json().catch(()=>({ok:false, msg:'Respuesta no válida'}));

      // Cierra la modal para evitar que el backdrop tape el SweetAlert
      $('#depositModal').modal('hide');
      // pequeño delay para permitir que desaparezca el backdrop
      await new Promise(res => setTimeout(res, 200));

      if (js.ok) {
        await Swal.fire({
          icon: 'success',
          title: 'Depósito registrado',
          text: 'Se marcó el depósito como realizado.',
          didOpen: (el) => { el.parentElement.style.zIndex = 2000; }
        });
        location.reload();
      } else {
        await Swal.fire({
          icon: 'error',
          title: 'Error',
          text: js.msg || 'No fue posible registrar el depósito.',
          didOpen: (el) => { el.parentElement.style.zIndex = 2000; }
        });
      }
    } catch (e) {
      // Asegura que el alert quede arriba si la modal aún no se cerró
      $('#depositModal').modal('hide');
      await new Promise(res => setTimeout(res, 200));
      await Swal.fire({
        icon: 'error',
        title: 'Error',
        text: 'Fallo de red o servidor.',
        didOpen: (el) => { el.parentElement.style.zIndex = 2000; }
      });
    } finally {
      submitBtn.disabled = false;
      spinner.classList.add('d-none');
    }
  });
}

</script>
<?php endif; ?>

<?php if ($estadoActual === 1 && $esFinanzas): ?>
<script>
  // Copiar al portapapeles
  document.querySelectorAll('.copy-btn').forEach(btn => {
    btn.addEventListener('click', async () => {
      const txt = btn.getAttribute('data-copy') || '';
      try {
        await navigator.clipboard.writeText(txt);
        Swal.fire({toast:true, icon:'success', title:'Copiado', position:'top-end', showConfirmButton:false, timer:1200});
      } catch(e) {
        const ta = document.createElement('textarea'); ta.value = txt; document.body.appendChild(ta); ta.select();
        try { document.execCommand('copy'); Swal.fire({toast:true, icon:'success', title:'Copiado', position:'top-end', showConfirmButton:false, timer:1200}); }
        finally { document.body.removeChild(ta); }
      }
    });
  });

  // Imprimir ficha
  document.getElementById('btnPrint')?.addEventListener('click', () => { window.print(); });

  // Registrar depósito (nota en observaciones)
  const form = document.getElementById('formDeposito');
  if (form) {
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const btn = form.querySelector('button[type="submit"]');
      const old = btn.innerHTML; btn.disabled = true;
      btn.innerHTML = '<span class="spinner-border spinner-border-sm mr-1"></span> Guardando...';
      try {
        const fd = new FormData(form);
        const r  = await fetch(form.action, { method:'POST', body:fd });
        const js = await r.json().catch(()=>({ok:false}));
        if (js.ok) {
          await Swal.fire('Registrado', 'Se agregó la nota de depósito en Observaciones.', 'success');
          location.reload();
        } else {
          await Swal.fire('Error', js.msg || 'No fue posible registrar.', 'error');
        }
      } catch(e) {
        await Swal.fire('Error', 'Fallo de red o servidor.', 'error');
      } finally { btn.disabled = false; btn.innerHTML = old; }
    });
  }
</script>
<?php endif; ?>

<?php if ($estadoActual === 8 && $esDueno): ?>
<script>
// Recalcular total = subtotal + IVA (formulario "agregar")
document.querySelectorAll('.calc-add').forEach(el => {
  el.addEventListener('input', () => {
    const form = document.getElementById('form-add-fact');
    const sub = parseFloat(form.subtotal.value || 0);
    const iva = parseFloat(form.iva.value || 0);
    form.total.value = (sub + iva).toFixed(2);
  });
});

// ====== helper: enviar a finanzas (estado = 6) ======
async function enviarAFinanzasAhora() {
  const fd = new FormData();
  fd.append('id', String(REPORTE_ID));
  fd.append('estado', '6'); // Comprobación en Revisión (Finanzas)
  const r = await fetch('php/anticipo_cambiar_estado.php', { method: 'POST', body: fd });
  const js = await r.json().catch(()=>({ok:false, msg:'Respuesta no válida'}));
  if (!js.ok) throw new Error(js.msg || 'No fue posible enviar a Finanzas');
}

// ================== OCR: helpers + attach ==================
(function(){
  function createOverlay(scope, title, subtitle){
    if (!scope) return null;
    scope.classList.add('is-ocring');
    let ov = scope.querySelector('.ocr-overlay');
    if (ov) return ov;
    ov = document.createElement('div');
    ov.className = 'ocr-overlay';
    ov.innerHTML = `
      <div class="ocr-spinner" aria-hidden="true"></div>
      <div class="h6 mb-1" style="font-weight:700;">${title || 'Analizando comprobante...'}</div>
      <div class="small" style="color:#334155;">${subtitle || 'Estamos leyendo tu archivo. Puedes seguir capturando otros campos.'}</div>
      <div class="ocr-progress" aria-label="Progreso de OCR"><div class="ocr-bar"></div></div>
    `;
    scope.appendChild(ov);
    return ov;
  }
  window.__createOverlay = createOverlay;

  function updateProgress(scope, p){
    const bar = scope?.querySelector('.ocr-bar');
    if (bar) bar.style.width = Math.max(0, Math.min(100, Math.round(p*100))) + '%';
  }

  function parseMoneyStr(s){
    s = (s||'').toString().replace(/[^\d,.\-]/g,'').trim();
    if (s.includes(',') && s.includes('.')) s = s.replace(/,/g,'');
    else if (s.includes(',')) s = s.replace(',','.');
    const n = parseFloat(s);
    return isNaN(n) ? null : n;
  }

  function fillIfEmpty(form, name, val){
    if (!form || val===undefined || val===null || val==='') return;
    const el = form.querySelector(`[name="${name}"]`);
    if (!el) return;
    if (el.value) return;
    if (name==='fecha_factura'){
      const m = String(val).match(/(\d{2})[\/\-](\d{2})[\/\-](\d{4})/);
      el.value = m ? `${m[3]}-${m[2]}-${m[1]}` : String(val);
      return;
    }
    if (['subtotal','iva','total'].includes(name)){
      const n = typeof val === 'number' ? val : parseMoneyStr(val);
      if (n!==null) el.value = n.toFixed(2);
      return;
    }
    el.value = String(val).slice(0,200);
  }

  async function doOCR(file, scopeForm){
    const logger = m => { if (typeof m?.progress === 'number') updateProgress(scopeForm, m.progress); };
    let text = '';

    if (file.type === 'application/pdf'){
      const arr = new Uint8Array(await file.arrayBuffer());
      const pdf = await pdfjsLib.getDocument({data: arr}).promise;
      const page = await pdf.getPage(1);
      const vp   = page.getViewport({scale: 2});
      const cnv  = document.createElement('canvas');
      cnv.width  = vp.width; cnv.height = vp.height;
      await page.render({canvasContext: cnv.getContext('2d'), viewport: vp}).promise;
      const res = await Tesseract.recognize(cnv, 'spa+eng', { logger });
      text = res?.data?.text || '';
    } else if (file.type.startsWith('image/')){
      const res = await Tesseract.recognize(file, 'spa+eng', { logger });
      text = res?.data?.text || '';
    } else {
      throw new Error('Formato no soportado');
    }

    const fecha    = (text.match(/(\d{2}[\/\-]\d{2}[\/\-]\d{4})/)||[])[1] || '';
    const totalStr = (text.match(/Total\s*[:\-]?\s*\$?\s*([\d.,]+)/i)||[])[1] || '';
    const subStr   = (text.match(/Subtotal\s*[:\-]?\s*\$?\s*([\d.,]+)/i)||[])[1] || '';
    const ivaStr   = (text.match(/\bIVA\b\s*[:\-]?\s*\$?\s*([\d.,]+)/i)||[])[1] || '';

    const total    = parseMoneyStr(totalStr);
    const subtotal = parseMoneyStr(subStr);
    const iva      = parseMoneyStr(ivaStr);

    const lines    = text.split(/\n+/).map(s=>s.trim()).filter(Boolean);
    const concepto = (lines[0] || '').slice(0,90);

    let proveedor = '';
    for (let i=0;i<Math.min(lines.length,6);i++){
      const L = lines[i].toUpperCase();
      if (/(S\.?A\.?|S\.? DE R\.?L\.?|SAPI|SOCIEDAD|COMPAÑ|EMPRESA|HOTEL|RESTAURANTE)/.test(L)){
        proveedor = lines[i]; break;
      }
    }
    if (!proveedor) proveedor = lines[1] || '';

    return { fecha, proveedor, concepto, subtotal, iva, total };
  }

  function attachOCR(input){
    if (!input) return;
    input.addEventListener('change', async (ev) => {
      const file = ev.target.files && ev.target.files[0];
      if (!file) return;

      const form = ev.target.closest('.ocr-scope') || ev.target.closest('form') || ev.target.parentElement;
      if (!form) return;

      const overlay = createOverlay(form);
      try{
        const data = await doOCR(file, form);
        fillIfEmpty(form, 'fecha_factura', data.fecha);
        fillIfEmpty(form, 'proveedor',     data.proveedor);
        fillIfEmpty(form, 'concepto',      data.concepto);
        fillIfEmpty(form, 'subtotal',      data.subtotal);
        fillIfEmpty(form, 'iva',           data.iva);

        let tot = data.total;
        if ((tot===null || tot===undefined || isNaN(tot)) && (data.subtotal!=null || data.iva!=null)){
          const s = typeof data.subtotal==='number' ? data.subtotal : (parseMoneyStr(data.subtotal) || 0);
          const v = typeof data.iva==='number' ? data.iva : (parseMoneyStr(data.iva) || 0);
          tot = s + v;
        }
        fillIfEmpty(form, 'total', tot);

        Swal.fire({toast:true, position:'top-end', icon:'info', title:'OCR completado', text:'Verifica y ajusta si es necesario.', timer:2500, showConfirmButton:false});
      }catch(e){
        console.warn('OCR error', e);
        Swal.fire('No se pudo leer el archivo','Puedes capturar los campos manualmente.','warning');
      }finally{
        const ov = form.querySelector('.ocr-overlay'); if (ov) ov.remove(); form.classList.remove('is-ocring');
      }
    });
  }
window.attachOCR = attachOCR; 
  // Conectar inputs: agregar + editar
  const addInput = document.querySelector('#form-add-fact input[name="factura"]');
  if (addInput) attachOCR(addInput);
  document.querySelectorAll('.form-edit-fact input[name="factura"]').forEach(attachOCR);
})();
  
// ================== Agregar comprobante (AJAX + inserción) ==================
(function(){
  const form = document.getElementById('form-add-fact');
  if(!form) return;

  const btn = document.getElementById('btnAddFactSubmit');
  const editableContainer = document.getElementById('editableListContainer');
  const countBadge = document.getElementById('facturasCount');
  const AUTO_ENVIAR_A_FINANZAS_TRAS_AGREGAR = false;

  function ensureTable(){
    let tbody = document.getElementById('facturasEditableTbody');
    if (tbody) return tbody;
    editableContainer.innerHTML = `
      <div class="table-responsive">
        <table id="facturasEditableTable" class="table table-clean">
          <thead>
            <tr>
              <th style="width:80px">Archivo</th>
              <th>Tipo</th>
              <th>Fecha</th>
              <th>Concepto</th>
              <th>Proveedor</th>
              <th class="text-right" style="width:120px">Subtotal</th>
              <th class="text-right" style="width:120px">IVA</th>
              <th class="text-right" style="width:140px">Total</th>
              <th style="width:180px"></th>
            </tr>
          </thead>
          <tbody id="facturasEditableTbody"></tbody>
        </table>
      </div>
    `;
    return document.getElementById('facturasEditableTbody');
  }

  function actualizarContadorFacturas(delta){
    if (!countBadge) return;
    const n = parseInt((countBadge.textContent.trim().match(/\d+/)||['0'])[0], 10) || 0;
    countBadge.textContent = `${Math.max(0, n + (delta||0))} archivo(s)`;
  }

  function optionList(selectedId){
    return TIPOS_GASTO.map(t => `<option value="${t.id}" ${Number(selectedId)===Number(t.id)?'selected':''}>${t.txt}</option>`).join('');
  }
  const isImg = u => /\.(jpe?g|png|gif|webp)$/i.test(u||'');
  const isPdf = u => /\.pdf($|\?)/i.test(u||'');
  const escapeHtml = s => (s||'').toString().replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));

function absUrl(u){
  if(!u) return '';
  u = String(u).trim();
  if(/^https?:\/\//i.test(u)) return u;
  u = '/' + u.replace(/^\/+/, '');
  if(!u.startsWith('/Connect/')) u = '/Connect' + (u.startsWith('/') ? '' : '/') + u.replace(/^\/+/,'');
  return u;
}
  function rowHTML(d){
    const url = absUrl(d.factura || '');
    const fecha = (d.fecha_factura || d.fecha || '').slice(0,10);
    const prov  = d.proveedor || '';
    const conc  = d.concepto || '';
    const sub   = (Number(d.subtotal)||0).toFixed(2);
    const iva   = (Number(d.iva)||0).toFixed(2);
    const tot   = (Number(d.total)||0).toFixed(2);
    const idGF  = Number(d.id_gastos_facturas||d.id||0);
    const idTG  = Number(d.id_tipo_gasto||0);

    const fileCell = url
      ? (isImg(url) ? `<a href="${url}" target="_blank" rel="noopener"><img src="${url}" class="file-thumb" alt="comprobante"></a>`
                    : (isPdf(url) ? `<a href="${url}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary btn-pill"><i class="feather icon-file-text"></i> PDF</a>`
                                  : `<span class="text-muted">—</span>`))
      : `<span class="text-muted">—</span>`;

    return `
      <tr class="row-flash">
        <td>${fileCell}</td>
        <td colspan="8">
          <form class="row align-items-end form-edit-fact ocr-scope" action="php/anticipo_factura_upsert.php" method="post" enctype="multipart/form-data">
            <input type="hidden" name="id_reporte" value="${REPORTE_ID}">
            <input type="hidden" name="id_gastos_facturas" value="${idGF}">
            <div class="col-md-3 mb-2">
              <label class="small text-muted mb-1">Tipo de gasto</label>
              <select class="form-control" name="id_tipo_gasto" required>${optionList(idTG)}</select>
            </div>
            <div class="col-md-2 mb-2">
              <label class="small text-muted mb-1">Fecha</label>
              <input type="date" class="form-control" name="fecha_factura" value="${fecha}">
            </div>
            <div class="col-md-7 mb-2">
              <label class="small text-muted mb-1">Proveedor</label>
              <input type="text" class="form-control" name="proveedor" value="${escapeHtml(prov)}" maxlength="150">
            </div>
            <div class="col-md-12 mb-2">
              <label class="small text-muted mb-1">Concepto</label>
              <input type="text" class="form-control" name="concepto" value="${escapeHtml(conc)}" maxlength="200">
            </div>
            <div class="col-md-2 mb-2">
              <label class="small text-muted mb-1">Subtotal</label>
              <input type="number" step="0.01" min="0" class="form-control calc-row" name="subtotal" value="${sub}">
            </div>
            <div class="col-md-2 mb-2">
              <label class="small text-muted mb-1">IVA</label>
              <input type="number" step="0.01" min="0" class="form-control calc-row" name="iva" value="${iva}">
            </div>
            <div class="col-md-2 mb-2">
              <label class="small text-muted mb-1">Total</label>
              <input type="number" step="0.01" min="0" class="form-control" name="total" value="${tot}">
            </div>
            <div class="col-md-4 mb-2">
              <label class="small text-muted mb-1">Reemplazar archivo (opcional)</label>
              <input type="file" class="form-control" name="factura" accept=".jpg,.jpeg,.png,.gif,.webp,.pdf">
            </div>
            <div class="col-md-2 mb-2">
              <button type="submit" class="btn btn-success btn-pill w-100"><i class="feather icon-save"></i> Guardar</button>
            </div>
            <div class="col-md-2 mb-2">
              <button type="button" class="btn btn-outline-danger btn-pill w-100 btn-del-fact" data-id="${idGF}">
                <i class="feather icon-trash-2"></i> Eliminar
              </button>
            </div>
          </form>
        </td>
      </tr>
    `;
  }

  function bindEditRowCalc(form){
    const recalc = () => {
      const sub = parseFloat(form.subtotal.value || 0);
      const iva = parseFloat(form.iva.value || 0);
      form.total.value = (sub + iva).toFixed(2);
    };
    form.querySelectorAll('.calc-row').forEach(el => el.addEventListener('input', recalc));
  }

  function wireDeleteButton(btn){
    btn.addEventListener('click', async () => {
      const id = btn.getAttribute('data-id');
      if (!id) return;
      const conf = await Swal.fire({
        icon:'warning', title:'Eliminar comprobante',
        text:'¿Seguro que deseas eliminar este comprobante?',
        confirmButtonText:'Sí, eliminar', cancelButtonText:'Cancelar', showCancelButton:true
      });
      if (!conf.isConfirmed) return;
      try{
        const fd = new FormData();
        fd.append('id_gastos_facturas', id);
        fd.append('id_reporte', String(REPORTE_ID));
        const r = await fetch('php/anticipo_factura_eliminar.php', { method:'POST', body:fd });
        const js = await r.json().catch(()=>({ok:false}));
        if (js.ok){
          const tr = btn.closest('tr'); if (tr && tr.parentElement) tr.parentElement.removeChild(tr);
          const tbody = document.getElementById('facturasEditableTbody');
          if (!tbody || !tbody.children.length){
            const cont = document.getElementById('editableListContainer');
            if (cont) cont.innerHTML = '<div id="noFactsNote" class="note">No tienes comprobantes aún. Usa el formulario de arriba para agregarlos.</div>';
          }
          await Swal.fire('Eliminado', 'El comprobante fue eliminado.', 'success');
          actualizarContadorFacturas(-1);
        } else {
          await Swal.fire('Error', js.msg || 'No fue posible eliminar.', 'error');
        }
      } catch(e){
        await Swal.fire('Error', 'Fallo de red o servidor.', 'error');
      }
    });
  }

  // Conexiones iniciales para filas existentes
  document.querySelectorAll('.form-edit-fact').forEach(f => {
    bindEditRowCalc(f);
    f.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const b = f.querySelector('button[type="submit"]');
      const old = b ? b.innerHTML : '';
      if (b){ b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm mr-1"></span> Guardando...'; }
      try {
        const fd = new FormData(f); fd.append('ajax','1');
        const r = await fetch(f.action, { method:'POST', body:fd });
        const js = await r.json().catch(()=>({ok:false}));
        if (js.ok){
          Swal.fire({toast:true, position:'top-end', icon:'success', title:'Guardado', timer:1800, showConfirmButton:false});
        } else {
          await Swal.fire('Error', js.msg || 'No fue posible guardar.', 'error');
        }
      } finally {
        if (b){ b.disabled = false; b.innerHTML = old; }
      }
    });
  });
  document.querySelectorAll('.btn-del-fact').forEach(wireDeleteButton);

  form.addEventListener('submit', async (ev)=>{
    ev.preventDefault();
    if(!btn) return;

    btn.disabled = true;
    const oldHTML = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm mr-1" role="status" aria-hidden="true"></span> Agregando...';

    const overlay = window.__createOverlay ? window.__createOverlay(form, 'Agregando comprobante...', 'Subiendo archivo y guardando…') : null;

    try{
      const fd = new FormData(form);
      fd.append('ajax','1');

      const r = await fetch(form.action, { method:'POST', body:fd });
      const isJSON = r.headers.get('content-type')?.includes('application/json');
      if (!isJSON){ location.reload(); return; }
      const js = await r.json();

      if (js && js.ok){
        const tbody   = ensureTable();
        const payload = js.data || js.factura || {};
        tbody.insertAdjacentHTML('afterbegin', rowHTML(payload));
        const newRow  = tbody.firstElementChild;

        const editForm = newRow.querySelector('form.form-edit-fact');
        if (editForm) {
          bindEditRowCalc(editForm);
          editForm.addEventListener('submit', async (ev2) => {
            ev2.preventDefault();
            const b2 = editForm.querySelector('button[type="submit"]');
            const old2 = b2 ? b2.innerHTML : '';
            if (b2){ b2.disabled = true; b2.innerHTML = '<span class="spinner-border spinner-border-sm mr-1"></span> Guardando...'; }
            try{
              const fd2 = new FormData(editForm);
              fd2.append('ajax','1');
              const r2 = await fetch(editForm.action, { method:'POST', body:fd2 });
              const js2 = await r2.json().catch(()=>({ok:false}));
              if (js2.ok){
                Swal.fire({toast:true, position:'top-end', icon:'success', title:'Guardado', timer:1800, showConfirmButton:false});
              } else {
                await Swal.fire('Error', js2.msg || 'No fue posible guardar.', 'error');
              }
            } finally {
              if (b2){ b2.disabled = false; b2.innerHTML = old2; }
            }
          });
        }

        const delBtn = newRow.querySelector('.btn-del-fact');
        if (delBtn) wireDeleteButton(delBtn);

        actualizarContadorFacturas(+1);

        const newFileInput = newRow.querySelector('input[name="factura"]');
        if (newFileInput && typeof attachOCR === 'function') attachOCR(newFileInput);

        form.reset();

        await Swal.fire({toast:true, position:'top-end', icon:'success', title:'Comprobante agregado', text:'Revisa y cuando termines, reenvía a tu jefe.', timer:3000, showConfirmButton:false});

        try {
          if (AUTO_ENVIAR_A_FINANZAS_TRAS_AGREGAR) {
            await enviarAFinanzasAhora();
            await Swal.fire('Enviado', 'Tu comprobación fue enviada a Finanzas.', 'success');
            location.reload();
          } else {
            const conf = await Swal.fire({
              icon: 'question',
              title: 'Enviar a Finanzas',
              text: 'Tu comprobante se agregó. ¿Deseas enviar tu comprobación a Finanzas ahora?',
              showCancelButton: true,
              confirmButtonText: 'Enviar ahora',
              cancelButtonText: 'Más tarde'
            });
            if (conf.isConfirmed) {
              await enviarAFinanzasAhora();
              await Swal.fire('Enviado', 'Tu comprobación fue enviada a Finanzas.', 'success');
              location.reload();
            }
          }
        } catch (e) {
          await Swal.fire('Error', (e && e.message) ? e.message : 'No fue posible enviar a Finanzas.', 'error');
        }
      } else {
        await Swal.fire('Error', (js && js.msg) ? js.msg : 'No fue posible agregar el comprobante.', 'error');
      }
    } catch(e){
      console.error(e);
      await Swal.fire('Error','Fallo de red o servidor.','error');
    } finally {
      btn.disabled = false;
      btn.innerHTML = oldHTML;
      if (overlay){
        const ov = form.querySelector('.ocr-overlay');
        if (ov) ov.remove();
        form.classList.remove('is-ocring');
      }
    }
  });
})();

// ================== Botón: reenviar a Jefatura ==================
(function(){
  const btn = document.getElementById('btnReenviarJefatura');
  if (!btn) return;
  btn.addEventListener('click', async () => {
    const conf = await Swal.fire({
      icon: 'question',
      title: 'Enviar nuevamente a aprobación',
      text: 'Se enviará tu comprobación a tu jefe directo para revisión.',
      showCancelButton: true,
      confirmButtonText: 'Sí, enviar',
      cancelButtonText: 'Cancelar'
    });
    if (!conf.isConfirmed) return;

    btn.disabled = true;
    const old = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm mr-1"></span> Enviando...';
    try {
      const fd = new FormData();
      fd.append('id', String(REPORTE_ID));
      fd.append('estado', '5'); // Comprobación en Revisión (Jefatura)
      const r = await fetch('php/anticipo_cambiar_estado.php', { method:'POST', body:fd });
      const js = await r.json().catch(()=>({ok:false}));
      if (js.ok){
        await Swal.fire('Enviado', 'Tu comprobación fue enviada a tu jefe para revisión.', 'success');
        location.reload();
      } else {
        await Swal.fire('Error', js.msg || 'No fue posible cambiar el estado.', 'error');
      }
    } catch(e){
      await Swal.fire('Error', 'Fallo de red o servidor.', 'error');
    } finally {
      btn.disabled = false;
      btn.innerHTML = old;
    }
  });
})();
(function(){
  const btn = document.getElementById('btnEnviarFinanzasDesde8');
  if (!btn) return;
  btn.addEventListener('click', async () => {
    const conf = await Swal.fire({
      icon: 'question',
      title: 'Enviar a Finanzas',
      text: 'Se enviará tu comprobación directamente a Finanzas para revisión.',
      showCancelButton: true,
      confirmButtonText: 'Sí, enviar',
      cancelButtonText: 'Cancelar'
    });
    if (!conf.isConfirmed) return;

    btn.disabled = true;
    const old = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm mr-1"></span> Enviando...';
    try{
      const fd = new FormData();
      fd.append('id', String(REPORTE_ID));
      fd.append('estado', '6'); // Revisión Finanzas

      const r = await fetch('php/anticipo_cambiar_estado.php', { method:'POST', body:fd });
      const js = await r.json().catch(()=>({ok:false}));
      if (js.ok){
        await Swal.fire('Enviado', 'Tu comprobación fue enviada a Finanzas.', 'success');
        location.reload();
      } else {
        await Swal.fire('Error', js.msg || 'No fue posible cambiar el estado.', 'error');
      }
    } catch(e){
      await Swal.fire('Error', 'Fallo de red o servidor.', 'error');
    } finally {
      btn.disabled = false;
      btn.innerHTML = old;
    }
  });
})();
</script>
<?php endif; ?>

<!-- Fallback para ocultar el loader aunque algún JS falle -->
<script>
(function(){
  function hideLoader(){
    var el = document.querySelector('.loader-bg');
    if (el) { el.style.display = 'none'; el.classList.add('d-none'); }
  }
  window.addEventListener('load', hideLoader);
  setTimeout(hideLoader, 4000);
})();
</script>

</body>
</html>
