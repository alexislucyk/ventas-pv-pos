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
    // Forzar emulación de prepared statements para evitar conflicto de collation
    // en MySQL 8: los parámetros nativos heredan collation_server (utf8mb4_0900_ai_ci)
    // en lugar de collation_connection (utf8mb4_spanish2_ci), lo que causa
    // "Illegal mix of collations" al comparar con columnas utf8mb4_spanish2_ci.
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);

    // 3b. MATCH EXACTO POR CÓDIGO: si existe exactamente UN producto cuyo cod_prod
    // coincide con la búsqueda (ej: escaneo de código de barras), devolvemos solo
    // ese producto. Evita que el lector cargue una lista con varios resultados.
    $es_match_exacto = false;
    $stmtExact = $pdo->prepare("SELECT COUNT(*) FROM productos p
                                WHERE p.cod_prod = ?
                                AND p.empresa_id = ?");
    $stmtExact->execute([$busqueda, $empresa_id]);
    $es_match_exacto = ((int)$stmtExact->fetchColumn() === 1);

    if ($es_match_exacto) {
        $cond_cod = "p.cod_prod = ?";
        $params_cod = [$busqueda];
    } else {
        $cond_cod = "(p.cod_prod LIKE ? OR p.descripcion LIKE ?)";
        $params_cod = [$param_busqueda, $param_busqueda];
    }

    // 4. CONSULTA SQL CON SENTENCIA PREPARADA
    // Importante: los stocks pueden tener empresa_id distinto al de sesión por migración;
    // por eso el JOIN usa p.empresa_id (la del producto) como fallback para el stock.
    if ($sucursal_id == 0) {
        // Central: sumar stock de TODAS las sucursales (sin filtrar por empresa en stocks,
        // porque pueden tener empresa_id viejo por migración)
        $sql = "SELECT p.cod_prod, p.descripcion, p.p_compra, p.p_venta, p.moneda, p.rubro, p.unidad_medida, p.es_consignacion,
                       COALESCE((SELECT SUM(s2.stock_actual) FROM stocks s2 WHERE s2.cod_prod = p.cod_prod), 0) AS stock 
                FROM productos p 
                WHERE $cond_cod
                AND p.empresa_id = ?
                ORDER BY p.descripcion
                LIMIT 50";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge($params_cod, [$empresa_id]));
    } else {
        $sql = "SELECT p.cod_prod, p.descripcion, p.p_compra, p.p_venta, p.moneda, p.rubro, p.unidad_medida, p.es_consignacion, COALESCE(s.stock_actual, 0) AS stock 
                FROM productos p 
                LEFT JOIN stocks s ON p.cod_prod = s.cod_prod AND s.sucursal_id = ?
                WHERE $cond_cod
                AND p.empresa_id = ?
                ORDER BY p.descripcion
                LIMIT 50";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([$sucursal_id], $params_cod, [$empresa_id]));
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