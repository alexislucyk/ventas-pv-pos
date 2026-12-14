<?php
// pages/buscar_producto_ajax.php

header('Content-Type: application/json');

// 1. INCLUSIÓN DE CONFIGURACIÓN
require '../config/db_config.php'; 

$empresa_id = $_SESSION['empresa_id'] ?? null;
$sucursal_id = $_SESSION['sucursal_id'] ?? 1;

// 2. VALIDACIÓN DEL PARÁMETRO DE BÚSQUEDA
if (!isset($_GET['q']) || empty(trim($_GET['q'])) || !$empresa_id) {
    echo json_encode([]);
    exit;
}

// 3. DEFINICIÓN DE LA BÚSQUEDA
$busqueda = trim($_GET['q']);
$param_busqueda = '%' . $busqueda . '%';

try {
    // Usar consultas directas con quote() en vez de prepared statements nativos.
    // MySQL 8 asigna collation_server (utf8mb4_0900_ai_ci) a los parámetros de
    // prepared statements, lo choca con columnas utf8mb4_spanish2_ci (error 1267).
    // Los literales de SQL heredan collation_connection (utf8mb4_spanish2_ci),
    // coincidiendo con las columnas y evitando el conflicto.
    $pdo->exec("SET collation_connection = utf8mb4_spanish2_ci");

    $q_quoted   = $pdo->quote($busqueda);           // 'valor' escapado y entre comillas
    $q_param    = $pdo->quote($param_busqueda);     // '%valor%' escapado y entre comillas
    $emp_id     = (int)$empresa_id;

    // 3b. MATCH EXACTO POR CÓDIGO
    $es_match_exacto = false;
    $stmtExact = $pdo->query("SELECT COUNT(*) FROM productos p
                              WHERE p.cod_prod = {$q_quoted}
                              AND p.empresa_id = {$emp_id}");
    $es_match_exacto = ((int)$stmtExact->fetchColumn() === 1);

    if ($es_match_exacto) {
        $cond_cod = "p.cod_prod = {$q_quoted}";
    } else {
        $cond_cod = "(p.cod_prod LIKE {$q_param} OR p.descripcion LIKE {$q_param})";
    }

    // 4. CONSULTA SQL PRINCIPAL
    if ($sucursal_id == 0) {
        $sql = "SELECT p.cod_prod, p.descripcion, p.p_compra, p.p_venta, p.moneda, p.rubro, p.unidad_medida, p.es_consignacion,
                       COALESCE((SELECT SUM(s2.stock_actual) FROM stocks s2 WHERE s2.cod_prod COLLATE utf8mb4_spanish2_ci = p.cod_prod), 0) AS stock 
                FROM productos p 
                WHERE {$cond_cod}
                AND p.empresa_id = {$emp_id}
                ORDER BY p.descripcion
                LIMIT 50";
        $stmt = $pdo->query($sql);
    } else {
        $suc_id = (int)$sucursal_id;
        $sql = "SELECT p.cod_prod, p.descripcion, p.p_compra, p.p_venta, p.moneda, p.rubro, p.unidad_medida, p.es_consignacion, COALESCE(s.stock_actual, 0) AS stock 
                FROM productos p 
                LEFT JOIN stocks s ON p.cod_prod = s.cod_prod COLLATE utf8mb4_spanish2_ci AND s.sucursal_id = {$suc_id}
                WHERE {$cond_cod}
                AND p.empresa_id = {$emp_id}
                ORDER BY p.descripcion
                LIMIT 50";
        $stmt = $pdo->query($sql);
    }

    $productos = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $cache_path = dirname(__FILE__) . '/../cache/dolar_cache.json';
    $dolar_operativo = null;
    if (file_exists($cache_path)) {
        $cache = json_decode(file_get_contents($cache_path), true);
        if (is_array($cache) && isset($cache['venta']) && is_numeric($cache['venta'])) {
            $dolar_operativo = (float)$cache['venta'] * 1.02;
        }
    }

    foreach ($productos as &$p) {
        $p['p_venta_pesos'] = null;
        if (($p['moneda'] ?? '') === 'dolar' && $dolar_operativo && $dolar_operativo > 0) {
            $p['p_venta_pesos'] = (float)$p['p_venta'] * $dolar_operativo;
        }
    }
    unset($p);

    echo json_encode($productos);

} catch (Exception $e) {
    error_log("Error en la búsqueda AJAX: " . $e->getMessage() .
        " | q: " . var_export($busqueda ?? '', true) .
        " | empresa_id: " . var_export($empresa_id ?? null, true));
    http_response_code(500);
    echo json_encode(["error" => "Error interno al buscar productos.", "detalle" => $e->getMessage()]); 
}

?>