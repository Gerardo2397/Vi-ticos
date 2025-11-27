<?php
session_start();
if (empty($_SESSION['active'])) { header('Location: ../index.php'); exit; }
date_default_timezone_set('America/Mexico_City');
$idUsuario = (int)($_SESSION['id_usuario'] ?? 0);
$idRol     = (int)($_SESSION['id_rol'] ?? 0);

require_once dirname(__DIR__) . '/conexion.php';
$conexion->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

/* ---------- FOTO ---------- */
$avatarDefault = '/Connect/assets/images/avatar.png';
$avatarUrl     = $_SESSION['foto'] ?? null;

if (!function_exists('str_starts_with')) {
  function str_starts_with($h, $n) { return substr($h,0,strlen($n))===$n; }
}
if (!$avatarUrl) {
  $stmt = $conexion->prepare("SELECT foto FROM usuarios WHERE id_usuario = ? LIMIT 1");
  $stmt->execute([$idUsuario]);
  if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $f = trim((string)$row['foto']);
    if ($f !== '') {
      if (preg_match('#^https?://#i', $f) || str_starts_with($f,'/')) $avatarUrl = $f;
      else {
        $UPLOAD_BASE_URL = '/Connect/uploads/';
        $fs = rtrim($_SERVER['DOCUMENT_ROOT'],'/') . $UPLOAD_BASE_URL . ltrim($f,'/');
        $avatarUrl = is_file($fs) ? ($UPLOAD_BASE_URL . ltrim($f,'/')) : $avatarDefault;
      }
    }
  }
}
if (!$avatarUrl) $avatarUrl = $avatarDefault;

/* ---------- Helpers ---------- */
function money_mx($n){ return '$'.number_format((float)$n,2,'.',',').' MXN'; }
function estado_badge(int $id): string {
  $txt = [
    1=>'Aprobado', 2=>'Pendiente', 3=>'Rechazado', 4=>'Comprobado',
    5=>'Comp. en Revisión (Jefatura)', 6=>'Comp. en Revisión (Finanzas)',
    7=>'Comprobación Aprobada', 8=>'Comprobación Rechazada', 9=>'Pendiente de Depósito',
    10=>'Depósito Realizado'
  ][$id] ?? ('Estado '.$id);

  $cls = [
    1=>'success', 2=>'info', 3=>'danger', 4=>'secondary',
    5=>'warning', 6=>'primary', 7=>'success', 8=>'danger',
    9=>'warning',
    10=>'success'
  ][$id] ?? 'light';

  return '<span class="badge badge-'.$cls.' badge-pill">'.$txt.'</span>';
}

/* ---------- Identidades de rol ---------- */
$isFinanzas = ($idRol === 9);

/* ---------- ¿Tiene colaboradores? (jefatura) ---------- */
$stCols = $conexion->prepare("SELECT id_usuario, CONCAT(nombre,' ',apaterno) AS nom FROM usuarios WHERE jefe_dir = :j");
$stCols->execute([':j'=>$idUsuario]);
$colabs = $stCols->fetchAll(PDO::FETCH_ASSOC);
$esJefatura = count($colabs) > 0;

/* ---------- Data por vista ---------- */
$ahora90 = date('Y-m-d H:i:s', strtotime('-90 days'));

/* FINANZAS: 
 *   - Aprobados (estado=1) -> Anticipos pendientes de depósito
 *   - Comprobaciones (estados 6 y 7) -> flujo de comprobación
 */
$rowsFinAnt1 = [];
$rowsFin     = [];
$finAnt1Total = 0;
$finTotal6 = 0; 
$finTotal7 = 0;

if ($isFinanzas) {
  // Anticipos aprobados (pendientes de depósito)
  $stA1 = $conexion->prepare("
    SELECT r.id_reporte, r.fecha_creacion, r.total, r.fecha_inicio, r.fecha_fin, r.id_estado_anticipo,
           COALESCE(e.empresa,'') AS empresa,
           CONCAT(u.nombre,' ',u.apaterno) AS solicitante
    FROM reporte r
    LEFT JOIN empresa e ON e.id_empresa = r.id_empresa
    LEFT JOIN usuarios u ON u.id_usuario = r.id_usuario
    WHERE r.id_estado_anticipo = 1
    ORDER BY r.fecha_creacion DESC
    LIMIT 300
  ");
  $stA1->execute();
  $rowsFinAnt1 = $stA1->fetchAll(PDO::FETCH_ASSOC);
  foreach($rowsFinAnt1 as $r){ $finAnt1Total += (float)$r['total']; }

  // Comprobaciones (Finanzas y Aprobadas)
  $stF = $conexion->prepare("
  SELECT r.id_reporte, r.fecha_creacion, r.final, r.gastado, r.extra, r.id_estado_anticipo,
         COALESCE(e.empresa,'') AS empresa,
         CONCAT(u.nombre,' ',u.apaterno) AS solicitante
  FROM reporte r
  LEFT JOIN empresa e ON e.id_empresa = r.id_empresa
  LEFT JOIN usuarios u ON u.id_usuario = r.id_usuario
  WHERE r.id_estado_anticipo IN (6,7,9,10)
  ORDER BY r.id_estado_anticipo ASC, r.fecha_creacion DESC
  LIMIT 200
");
  $stF->execute();
  $rowsFin = $stF->fetchAll(PDO::FETCH_ASSOC);

  foreach($rowsFin as $r){
    if ((int)$r['id_estado_anticipo']===6) $finTotal6 += (float)$r['final'];
    if ((int)$r['id_estado_anticipo']===7) $finTotal7 += (float)$r['final'];
  }
}

/* JEFATURA: KPIs, bandeja de aprobación (estado=2) y accesos */
$kpiJ = ['pend'=>0,'aprob'=>0,'rech'=>0,'revJ'=>0,'revF'=>0,'apComp'=>0,'reComp'=>0,'total'=>0];
$ultJ = []; // últimos folios de colaboradores
$chartByColab = []; // totales por colaborador
$rowsJefPend = []; // Bandeja (estado=2)

if ($esJefatura) {
  // KPIs últimos 90 días de todos sus colaboradores
  $stK = $conexion->prepare("
    SELECT id_estado_anticipo, COUNT(*) AS c
    FROM reporte
    WHERE id_usuario IN (SELECT id_usuario FROM usuarios WHERE jefe_dir = :j)
      AND fecha_creacion >= :d
    GROUP BY id_estado_anticipo
  ");
  $stK->execute([':j'=>$idUsuario, ':d'=>$ahora90]);
  while($r = $stK->fetch(PDO::FETCH_ASSOC)){
    $kpiJ['total'] += (int)$r['c'];
    switch((int)$r['id_estado_anticipo']){
      case 1: $kpiJ['aprob'] += (int)$r['c']; break;
      case 2: $kpiJ['pend']  += (int)$r['c']; break;
      case 3: $kpiJ['rech']  += (int)$r['c']; break;
      case 5: $kpiJ['revJ']  += (int)$r['c']; break;
      case 6: $kpiJ['revF']  += (int)$r['c']; break;
      case 7: $kpiJ['apComp']+= (int)$r['c']; break;
      case 8: $kpiJ['reComp']+= (int)$r['c']; break;
    }
  }

  // Bandeja de aprobación (estado=2)
  $stJP = $conexion->prepare("
    SELECT r.id_reporte, r.fecha_creacion, r.total, r.fecha_inicio, r.fecha_fin, r.id_estado_anticipo,
           COALESCE(e.empresa,'') AS empresa,
           CONCAT(u.nombre,' ',u.apaterno) AS solicitante,
           u.foto
    FROM reporte r
    JOIN usuarios u ON u.id_usuario = r.id_usuario
    LEFT JOIN empresa e ON e.id_empresa = r.id_empresa
    WHERE u.jefe_dir = :j AND r.id_estado_anticipo = 2
    ORDER BY r.fecha_creacion DESC
    LIMIT 60
  ");
  $stJP->execute([':j'=>$idUsuario]);
  $rowsJefPend = $stJP->fetchAll(PDO::FETCH_ASSOC);

  // Totales por colaborador (para chart)
  $stC = $conexion->prepare("
    SELECT u.id_usuario, CONCAT(u.nombre,' ',u.apaterno) AS nom, COUNT(*) AS cnt
    FROM reporte r
    JOIN usuarios u ON u.id_usuario = r.id_usuario
    WHERE u.jefe_dir = :j AND r.fecha_creacion >= :d
    GROUP BY u.id_usuario, nom
    ORDER BY cnt DESC
    LIMIT 10
  ");
  $stC->execute([':j'=>$idUsuario, ':d'=>$ahora90]);
  $chartByColab = $stC->fetchAll(PDO::FETCH_ASSOC);

  // Últimos folios de colaboradores (accesos)
  $stU = $conexion->prepare("
    SELECT r.id_reporte, r.id_estado_anticipo, r.fecha_creacion, r.final,
           CONCAT(u.nombre,' ',u.apaterno) AS solicitante,
           COALESCE(e.empresa,'') AS empresa
    FROM reporte r
    JOIN usuarios u ON u.id_usuario = r.id_usuario
    LEFT JOIN empresa e ON e.id_empresa = r.id_empresa
    WHERE u.jefe_dir = :j
    ORDER BY r.fecha_creacion DESC
    LIMIT 12
  ");
  $stU->execute([':j'=>$idUsuario]);
  $ultJ = $stU->fetchAll(PDO::FETCH_ASSOC);
}

/* USUARIO GENERAL: sus estados (para donut) */
$kpiU = ['pend'=>0,'aprob'=>0,'rech'=>0,'revJ'=>0,'revF'=>0,'apComp'=>0,'reComp'=>0,'comp'=>0,'total'=>0];
if (!$isFinanzas && !$esJefatura) {
  $stKU = $conexion->prepare("
    SELECT id_estado_anticipo, COUNT(*) AS c
    FROM reporte
    WHERE id_usuario = :u AND fecha_creacion >= :d
    GROUP BY id_estado_anticipo
  ");
  $stKU->execute([':u'=>$idUsuario, ':d'=>$ahora90]);
  while($r=$stKU->fetch(PDO::FETCH_ASSOC)){
    $kpiU['total'] += (int)$r['c'];
    switch((int)$r['id_estado_anticipo']){
      case 1: $kpiU['aprob'] += (int)$r['c']; break;
      case 2: $kpiU['pend']  += (int)$r['c']; break;
      case 3: $kpiU['rech']  += (int)$r['c']; break;
      case 4: $kpiU['comp']  += (int)$r['c']; break;
      case 5: $kpiU['revJ']  += (int)$r['c']; break;
      case 6: $kpiU['revF']  += (int)$r['c']; break;
      case 7: $kpiU['apComp']+= (int)$r['c']; break;
      case 8: $kpiU['reComp']+= (int)$r['c']; break;
    }
  }
}

/* Tus últimos folios: SIEMPRE (para cualquier rol) */
$ultU = [];
$stUU = $conexion->prepare("
  SELECT r.id_reporte, r.id_estado_anticipo, r.fecha_creacion, r.final,
         COALESCE(e.empresa,'') AS empresa
  FROM reporte r
  LEFT JOIN empresa e ON e.id_empresa = r.id_empresa
  WHERE r.id_usuario = :u
  ORDER BY r.fecha_creacion DESC
  LIMIT 12
");
$stUU->execute([':u'=>$idUsuario]);
$ultU = $stUU->fetchAll(PDO::FETCH_ASSOC);

/* ---------- MIS SOLICITUDES (todas las del usuario logueado) ---------- */
$rowsMis = [];
$stMis = $conexion->prepare("
  SELECT
    r.id_reporte,
    r.id_estado_anticipo,
    r.fecha_creacion,
    r.fecha_inicio,
    r.fecha_fin,
    r.total,
    r.final,
    COALESCE(e.empresa,'') AS empresa
  FROM reporte r
  LEFT JOIN empresa e ON e.id_empresa = r.id_empresa
  WHERE r.id_usuario = :u
  ORDER BY r.fecha_creacion DESC
  LIMIT 300
");
$stMis->execute([':u' => $idUsuario]);
$rowsMis = $stMis->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="es">
<head>
  <title>Viáticos | Inicio</title>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=0, minimal-ui">
  <meta http-equiv="X-UA-Compatible" content="IE=edge" />
  <link rel="icon" href="assets/images/favicon.ico" type="image/x-icon">
  <link rel="stylesheet" href="assets/css/style.css">
  <style>
    .card-soft{border:0;border-radius:1rem;box-shadow:0 10px 28px rgba(0,0,0,.06)}
    .kpi{display:flex;align-items:center;gap:.75rem}
    .kpi .num{font-size:1.6rem;font-weight:800}
    .kpi .lbl{color:#6b7280}
    .avatar{width:44px;height:44px;border-radius:50%;object-fit:cover;border:2px solid #f3f4f6}
    .table-clean th{font-size:.78rem;text-transform:uppercase;color:#6b7280}
    .search-input{border-radius:999px}
    .btn-pill{border-radius:999px}
    .chip{display:inline-block;padding:.2rem .6rem;border-radius:999px;background:#f3f4f6;font-size:.78rem}
    /* Bandeja de aprobación (Jefatura) */
    .approvals-wrap{display:grid;grid-template-columns:repeat(1,1fr);gap:12px}
    @media(min-width:576px){.approvals-wrap{grid-template-columns:repeat(2,1fr)}}
    @media(min-width:992px){.approvals-wrap{grid-template-columns:repeat(3,1fr)}}
    .approval-card{position:relative;border-radius:1rem;border:1px solid #eef2f7;overflow:hidden;background:linear-gradient(180deg,#fff, #fafbff)}
    .approval-card .top{display:flex;gap:.75rem;padding:12px 14px;border-bottom:1px dashed #eef2f7;align-items:center;background:linear-gradient(90deg,#eef6ff,#fff)}
    .approval-card .badge-soft{background:#eef6ff;border:1px solid #cfe1ff;color:#0b5cff;border-radius:999px;padding:.15rem .55rem;font-weight:600;font-size:.74rem}
    .approval-card .body{padding:12px 14px}
    .approval-card .kv{display:flex;justify-content:space-between;margin:.22rem 0;color:#475569;font-size:.92rem}
    .approval-card .kv .k{color:#6b7280}
    .approval-card .actions{display:flex;gap:6px;padding:10px 14px;border-top:1px dashed #eef2f7;background:#fff}
    .approval-card .avatar{width:40px;height:40px;border:2px solid #e5e7eb}
    .empty-note{background:#f7f9fb;border:1px dashed #e5e7eb;border-radius:.8rem;padding:1rem;color:#64748b}
  </style>
</head>
<body>
  <div class="loader-bg"><div class="loader-track"><div class="loader-fill"></div></div></div>

  <?php include "assets/nav.php" ?>

  <div class="pcoded-main-container">
    <div class="pcoded-content">

      <div class="page-header">
        <div class="page-block">
          <div class="row align-items-center">
            <div class="col-md-8">
              <h5 class="m-b-5">¡Hola!</h5>
            </div>
          </div>
        </div>
      </div>

      <div class="row g-3">
    <!-- ===================== TUS ÚLTIMOS FOLIOS (arriba) ===================== -->
<div class="col-12">
  <div class="card card-soft">
    <div class="card-body">
      <h6 class="mb-3">Tus últimos folios</h6>
      <div class="table-responsive">
        <table class="table table-clean">
          <thead>
            <tr>
              <th>Folio</th>
              <th>Empresa</th>
              <th>Monto final</th>
              <th>Estado</th>
              <th>Creado</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach($ultU as $r): ?>
            <tr>
              <td>#<?= (int)$r['id_reporte'] ?></td>
              <td><?= htmlspecialchars($r['empresa']) ?></td>
              <td class="text-right"><?= money_mx($r['final'] ?: 0) ?></td>
              <td><?= estado_badge((int)$r['id_estado_anticipo']) ?></td>
              <?php
              $dt = new DateTime($r['fecha_creacion'], new DateTimeZone('UTC'));
              $dt->setTimezone(new DateTimeZone('America/Mexico_City'));
              ?>
              <td><?= $dt->format('d/m/Y H:i') ?></td>
              <td class="text-right">
                <a class="btn btn-sm btn-outline-primary btn-pill"
                   href="anticipo_detalle.php?id=<?= (int)$r['id_reporte'] ?>">Abrir</a>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if(!$ultU): ?>
            <tr><td colspan="6" class="text-muted">Aún no tienes solicitudes.</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>
<!-- =================== /TUS ÚLTIMOS FOLIOS (arriba) ====================== -->

        <?php if ($isFinanzas): ?>
          <!-- ===================== FINANZAS ===================== -->
          <div class="col-lg-4">
            <!-- KPI: Anticipos aprobados (pendientes de depósito) -->
            <div class="card card-soft">
              <div class="card-body">
                <div class="kpi mb-2">
                  <div class="num text-success"><?= number_format(count($rowsFinAnt1)) ?></div>
                  <div class="lbl">Anticipos aprobados (pendientes de depósito)</div>
                </div>
                <div class="small text-muted">Total a depositar</div>
                <div class="chip"><strong><?= money_mx($finAnt1Total) ?></strong></div>
              </div>
            </div>

            <!-- KPI: Comprobaciones (Finanzas / Aprobadas) -->
            <div class="card card-soft">
              <div class="card-body">
                <div class="kpi mb-2"><div class="num text-primary"><?= number_format(count(array_filter($rowsFin, fn($r)=> (int)$r['id_estado_anticipo']===6))) ?></div><div class="lbl">En revisión (Finanzas)</div></div>
                <div class="kpi mb-2"><div class="num text-success"><?= number_format(count(array_filter($rowsFin, fn($r)=> (int)$r['id_estado_anticipo']===7))) ?></div><div class="lbl">Comprobación aprobada</div></div>
                <div class="small text-muted">Totales estimados</div>
                <div class="d-flex justify-content-between">
                  <span class="chip">Rev. Fin: <strong><?= money_mx($finTotal6) ?></strong></span>
                  <span class="chip">Aprobadas: <strong><?= money_mx($finTotal7) ?></strong></span>
                </div>
              </div>
            </div>
          </div>

          <div class="col-lg-8">
            <!-- Tabla: Anticipos aprobados (pendientes de depósito) -->
            <div class="card card-soft">
              <div class="card-body">
                <div class="d-flex align-items-center justify-content-between mb-2">
                  <h6 class="mb-0">Anticipos aprobados (pendientes de depósito)</h6>
                  <input id="filtroFinAnt" class="form-control search-input" placeholder="Filtrar por folio, empresa o solicitante" style="max-width: 360px;">
                </div>
                <div class="table-responsive">
                  <table class="table table-clean" id="tablaFinAnt">
                    <thead>
                      <tr>
                        <th>Folio</th>
                        <th>Solicitante</th>
                        <th>Empresa</th>
                        <th>Rango</th>
                        <th class="text-right">Solicitado</th>
                        <th>Creado</th>
                        <th></th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach($rowsFinAnt1 as $r): 
                        $fi = $r['fecha_inicio'] ? date('d/m/Y', strtotime($r['fecha_inicio'])) : '—';
                        $ff = $r['fecha_fin']    ? date('d/m/Y', strtotime($r['fecha_fin']))    : '—';
                      ?>
                        <tr>
                          <td>#<?= (int)$r['id_reporte'] ?></td>
                          <td><?= htmlspecialchars($r['solicitante']) ?></td>
                          <td><?= htmlspecialchars($r['empresa']) ?></td>
                          <td><?= $fi ?> – <?= $ff ?></td>
                          <td class="text-right"><?= money_mx($r['total'] ?: 0) ?></td>
                          <td><?= date('d/m/Y H:i', strtotime($r['fecha_creacion'])) ?></td>
                          <td class="text-right">
                            <a class="btn btn-sm btn-primary btn-pill" href="anticipo_detalle.php?id=<?= (int)$r['id_reporte'] ?>">
                              Depositar
                            </a>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                      <?php if(!$rowsFinAnt1): ?>
                        <tr><td colspan="7" class="text-muted">Sin anticipos aprobados pendientes.</td></tr>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>

            <!-- Tabla: Comprobaciones -->
            <div class="card card-soft">
              <div class="card-body">
                <div class="d-flex align-items-center justify-content-between mb-2">
                  <h6 class="mb-0">Comprobaciones</h6>
                  <input id="filtroFin" class="form-control search-input" placeholder="Filtrar comprobaciones" style="max-width: 360px;">
                </div>
                <div class="table-responsive">
                  <table class="table table-clean" id="tablaFin">
                    <thead>
                      <tr>
                        <th>Folio</th><th>Solicitante</th><th>Empresa</th><th>Final</th><th>Estado</th><th>Creado</th><th></th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach($rowsFin as $r): ?>
                        <tr>
                          <td>#<?= (int)$r['id_reporte'] ?></td>
                          <td><?= htmlspecialchars($r['solicitante']) ?></td>
                          <td><?= htmlspecialchars($r['empresa']) ?></td>
                          <td class="text-right"><?= money_mx($r['final'] ?: 0) ?></td>
                          <td><?= estado_badge((int)$r['id_estado_anticipo']) ?></td>
                          <td><?= date('d/m/Y H:i', strtotime($r['fecha_creacion'])) ?></td>
                          <td class="text-right">
                            <a class="btn btn-sm btn-outline-primary btn-pill" href="anticipo_detalle.php?id=<?= (int)$r['id_reporte'] ?>">
                              Ver
                            </a>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                      <?php if(!$rowsFin): ?>
                        <tr><td colspan="7" class="text-muted">Sin comprobaciones en revisión.</td></tr>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          </div>

        <?php elseif ($esJefatura): ?>
          <!-- ===================== JEFATURA ===================== -->

          <!-- BANDEJA DE APROBACIÓN (estado=2) -->
          <div class="col-12">
            <div class="card card-soft">
              <div class="card-body">
                <div class="d-flex align-items-center justify-content-between mb-3">
                  <div>
                    <h6 class="mb-1">Bandeja de aprobación</h6>
                    <div class="text-muted small">Solicitudes enviadas por tu equipo que esperan tu decisión</div>
                  </div>
                  <div class="d-flex align-items-center" style="gap:.5rem">
                    <span class="chip">Pendientes: <strong><?= number_format(count($rowsJefPend)) ?></strong></span>
                    <input id="filtroPendJef" class="form-control search-input" placeholder="Filtrar por folio, empresa o colaborador" style="max-width:360px">
                  </div>
                </div>

                <?php if(!$rowsJefPend): ?>
                  <div class="empty-note">No hay solicitudes pendientes de aprobación de tus colaboradores.</div>
                <?php else: ?>
                  <div id="wrapPendJef" class="approvals-wrap">
                    <?php foreach($rowsJefPend as $p): 
                      $fi = $p['fecha_inicio'] ? date('d/m/Y', strtotime($p['fecha_inicio'])) : '—';
                      $ff = $p['fecha_fin']    ? date('d/m/Y', strtotime($p['fecha_fin']))    : '—';
                      $foto = trim((string)$p['foto']);
                      $avatar = $avatarDefault;
                      if ($foto !== '') {
                        if (preg_match('#^https?://#i',$foto) || substr($foto,0,1)==='/') $avatar = $foto;
                        else $avatar = '/Connect/uploads/'.ltrim($foto,'/');
                      }
                    ?>
                      <div class="approval-card" data-id="<?= (int)$p['id_reporte'] ?>">
                        <div class="top">
                          <img class="avatar" src="<?= htmlspecialchars($avatar) ?>" alt="avatar">
                          <div class="mr-auto">
                            <div><strong>#<?= (int)$p['id_reporte'] ?></strong> · <?= htmlspecialchars($p['empresa']) ?></div>
                            <div class="small text-muted"><?= htmlspecialchars($p['solicitante']) ?> · <?= date('d/m/Y H:i', strtotime($p['fecha_creacion'])) ?></div>
                          </div>
                          <span class="badge-soft">Pendiente</span>
                        </div>
                        <div class="body">
                          <div class="kv"><span class="k">Rango</span><span><?= $fi ?> – <?= $ff ?></span></div>
                          <div class="kv"><span class="k">Solicitado</span><span><strong><?= money_mx($p['total'] ?: 0) ?></strong></span></div>
                        </div>
                        <div class="actions">
                          <a href="anticipo_detalle.php?id=<?= (int)$p['id_reporte'] ?>" class="btn btn-light btn-pill">Ver detalle</a>
                          <button class="btn btn-success btn-pill btn-quick-approve" data-estado="1" data-id="<?= (int)$p['id_reporte'] ?>"><i class="feather icon-check-circle"></i> Aprobar</button>
                          <button class="btn btn-outline-danger btn-pill btn-quick-reject" data-estado="3" data-id="<?= (int)$p['id_reporte'] ?>"><i class="feather icon-x-circle"></i> Rechazar</button>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          </div>

          <!-- KPIs -->
          <div class="col-xl-3 col-md-6">
            <div class="card card-soft"><div class="card-body">
              <div class="kpi"><div class="num text-info"><?= (int)$kpiJ['pend'] ?></div><div class="lbl">Pendientes</div></div>
              <div class="kpi"><div class="num text-warning"><?= (int)$kpiJ['revJ'] ?></div><div class="lbl">Rev. Jefatura</div></div>
              <div class="kpi"><div class="num text-primary"><?= (int)$kpiJ['revF'] ?></div><div class="lbl">Rev. Finanzas</div></div>
            </div></div>
          </div>
          <div class="col-xl-3 col-md-6">
            <div class="card card-soft"><div class="card-body">
              <div class="kpi"><div class="num text-success"><?= (int)$kpiJ['aprob'] ?></div><div class="lbl">Aprobados</div></div>
              <div class="kpi"><div class="num text-success"><?= (int)$kpiJ['apComp'] ?></div><div class="lbl">Comp. Aprobadas</div></div>
            </div></div>
          </div>
          <div class="col-xl-3 col-md-6">
            <div class="card card-soft"><div class="card-body">
              <div class="kpi"><div class="num text-danger"><?= (int)$kpiJ['rech'] ?></div><div class="lbl">Rechazados</div></div>
              <div class="kpi"><div class="num text-danger"><?= (int)$kpiJ['reComp'] ?></div><div class="lbl">Comp. Rechazadas</div></div>
            </div></div>
          </div>
          <div class="col-xl-3 col-md-6">
            <div class="card card-soft"><div class="card-body">
              <div class="kpi"><div class="num"><?= (int)$kpiJ['total'] ?></div><div class="lbl">Total (90 días)</div></div>
              <div class="small text-muted mt-1"><?= count($colabs) ?> colaboradores</div>
            </div></div>
          </div>

          <div class="col-lg-7">
            <div class="card card-soft">
              <div class="card-body">
                <h6 class="mb-3">Actividad por colaborador (90 días)</h6>
                <div id="chartColabs"></div>
              </div>
            </div>
          </div>
          <div class="col-lg-5">
            <div class="card card-soft">
              <div class="card-body">
                <h6 class="mb-3">Accesos rápidos</h6>
                <?php foreach($ultJ as $r): ?>
                  <div class="d-flex align-items-center justify-content-between mb-2">
                    <div>
                      <div><strong>#<?= (int)$r['id_reporte'] ?></strong> · <?= htmlspecialchars($r['empresa']) ?></div>
                      <div class="small text-muted"><?= htmlspecialchars($r['solicitante']) ?> · <?= date('d/m/Y H:i', strtotime($r['fecha_creacion'])) ?></div>
                    </div>
                    <div><?= estado_badge((int)$r['id_estado_anticipo']) ?></div>
                    <div><a class="btn btn-sm btn-outline-primary btn-pill" href="anticipo_detalle.php?id=<?= (int)$r['id_reporte'] ?>">Abrir</a></div>
                  </div>
                <?php endforeach; ?>
                <?php if(!$ultJ): ?>
                  <div class="text-muted">Sin movimientos recientes.</div>
                <?php endif; ?>
              </div>
            </div>
          </div>

        <?php else: ?>
          <!-- ===================== USUARIO GENERAL ===================== -->
          <div class="col-lg-4">
            <div class="card card-soft"><div class="card-body">
              <div class="kpi mb-2"><div class="num text-info"><?= (int)$kpiU['pend'] ?></div><div class="lbl">Pendientes</div></div>
              <div class="kpi mb-2"><div class="num text-warning"><?= (int)$kpiU['revJ'] ?></div><div class="lbl">Rev. Jefatura</div></div>
              <div class="kpi mb-2"><div class="num text-primary"><?= (int)$kpiU['revF'] ?></div><div class="lbl">Rev. Finanzas</div></div>
              <div class="kpi"><div class="num text-success"><?= (int)$kpiU['aprob'] ?></div><div class="lbl">Aprobados</div></div>
            </div></div>

            <div class="card card-soft"><div class="card-body">
              <h6 class="mb-2">Resumen de estados</h6>
              <div id="chartUser"></div>
            </div></div>
          </div>

          

        <?php endif; ?>
      </div><!-- /row -->

    </div>
  </div>

  <!-- JS -->
  <script src="assets/js/vendor-all.min.js"></script>
  <script src="assets/js/plugins/bootstrap.min.js"></script>
  <script src="assets/js/ripple.js"></script>
  <script src="assets/js/pcoded.min.js"></script>
  <script src="assets/js/plugins/apexcharts.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

  <?php if ($isFinanzas): ?>
  <script>
    // Filtro simple de tablas (finanzas)
    (function(){
      const filtroAnt = document.getElementById('filtroFinAnt');
      const tbodyAnt  = document.querySelector('#tablaFinAnt tbody');
      if (filtroAnt && tbodyAnt){
        filtroAnt.addEventListener('input', ()=>{
          const q = filtroAnt.value.trim().toLowerCase();
          tbodyAnt.querySelectorAll('tr').forEach(tr=>{
            const show = tr.innerText.toLowerCase().includes(q);
            tr.style.display = show ? '' : 'none';
          });
        });
      }
      const filtroComp = document.getElementById('filtroFin');
      const tbodyComp  = document.querySelector('#tablaFin tbody');
      if (filtroComp && tbodyComp){
        filtroComp.addEventListener('input', ()=>{
          const q = filtroComp.value.trim().toLowerCase();
          tbodyComp.querySelectorAll('tr').forEach(tr=>{
            const show = tr.innerText.toLowerCase().includes(q);
            tr.style.display = show ? '' : 'none';
          });
        });
      }
    })();
  </script>
  <?php endif; ?>

  <?php if ($esJefatura): ?>
  <script>
    // Filtro de cards en Bandeja de aprobación
    (function(){
      const filtro = document.getElementById('filtroPendJef');
      const wrap   = document.getElementById('wrapPendJef');
      if (!filtro || !wrap) return;
      filtro.addEventListener('input', ()=>{
        const q = filtro.value.trim().toLowerCase();
        wrap.querySelectorAll('.approval-card').forEach(card => {
          const text = card.innerText.toLowerCase();
          card.style.display = text.includes(q) ? '' : 'none';
        });
      });
    })();

    // Acciones rápidas Aprobar/Rechazar
    (function(){
      const wrap = document.getElementById('wrapPendJef');
      if (!wrap) return;

      const TITLES = {1:'Aprobar solicitud', 3:'Rechazar solicitud'};
      const HINTS  = {1:'Solicitud aprobada', 3:'Solicitud rechazada'};

      async function changeState(id, estado, btn){
        const conf = await Swal.fire({
          icon:'question',
          title: TITLES[estado] || 'Confirmar acción',
          text: '¿Confirmas realizar esta acción para el folio #' + id + '?',
          showCancelButton: true,
          confirmButtonText: 'Sí, continuar',
          cancelButtonText: 'Cancelar'
        });
        if (!conf.isConfirmed) return;

        const old = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm mr-1"></span> Procesando...';

        try{
          const fd = new FormData();
          fd.append('id', String(id));
          fd.append('estado', String(estado));
          const r = await fetch('php/anticipo_cambiar_estado.php', { method:'POST', body: fd });
          const js = await r.json().catch(()=>({ok:false, msg:'Respuesta no válida'}));
          if (js.ok){
            // Quitar card de la bandeja
            const card = wrap.querySelector('.approval-card[data-id="'+id+'"]');
            if (card){ card.style.opacity = '0'; setTimeout(()=>card.remove(), 250); }
            Swal.fire('Hecho', HINTS[estado] || 'Acción realizada', 'success');
            // Si no quedan cards, muestra nota
            setTimeout(()=>{
              if (!wrap.children.length){
                wrap.parentElement.innerHTML = '<div class="empty-note">No hay solicitudes pendientes de aprobación de tus colaboradores.</div>';
              }
            }, 280);
          }else{
            await Swal.fire('Error', js.msg || 'No fue posible actualizar.', 'error');
          }
        }catch(e){
          await Swal.fire('Error', 'Fallo de red o servidor.', 'error');
        }finally{
          btn.disabled = false;
          btn.innerHTML = old;
        }
      }

      wrap.addEventListener('click', (ev)=>{
        const btn = ev.target.closest('.btn-quick-approve, .btn-quick-reject');
        if (!btn) return;
        const id = parseInt(btn.getAttribute('data-id'), 10);
        const estado = parseInt(btn.getAttribute('data-estado'), 10);
        if (!id || !estado) return;
        changeState(id, estado, btn);
      });
    })();
  </script>

  <script>
    // Chart por colaborador
    const series = [{
      name: 'Folios',
      data: <?= json_encode(array_map(fn($r)=>(int)$r['cnt'], $chartByColab)) ?>
    }];
    const cats = <?= json_encode(array_map(fn($r)=>$r['nom'], $chartByColab), JSON_UNESCAPED_UNICODE) ?>;

    new ApexCharts(document.querySelector('#chartColabs'), {
      chart:{ type:'bar', height:300, toolbar:{show:false} },
      plotOptions:{ bar:{ borderRadius:6, horizontal:false, columnWidth:'45%' } },
      dataLabels:{ enabled:false },
      series: series,
      xaxis:{ categories: cats, labels:{ rotate:-20 } }
    }).render();
  </script>
  <?php endif; ?>

  <?php if (!$isFinanzas && !$esJefatura): ?>
  <script>
    // Donut de estados del usuario
    const data = [
      <?= (int)$kpiU['pend'] ?>,
      <?= (int)$kpiU['revJ'] ?>,
      <?= (int)$kpiU['revF'] ?>,
      <?= (int)$kpiU['aprob'] ?>,
      <?= (int)$kpiU['rech'] ?>,
      <?= (int)$kpiU['comp'] ?>,
      <?= (int)$kpiU['apComp'] ?>,
      <?= (int)$kpiU['reComp'] ?>
    ];
    const labels = ['Pendiente','Rev. Jefatura','Rev. Finanzas','Aprobado','Rechazado','Comprobado','Comp. Aprobada','Comp. Rechazada'];

    new ApexCharts(document.querySelector('#chartUser'), {
      chart:{ type:'donut', height:300 },
      series: data,
      labels: labels,
      legend:{ position:'bottom' },
      dataLabels:{ enabled:false }
    }).render();
  </script>
  <?php endif; ?>
</body>
</html>
