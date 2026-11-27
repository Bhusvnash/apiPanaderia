-- =====================================================================
-- datos_prueba.sql  (OPCIONAL, solo para desarrollo y demostración)
-- Ejecutar DESPUÉS de esquema_panaderia.sql, sobre una base sin movimientos.
-- No lo ejecutes en la base de pruebas automáticas: los tests parten del
-- esquema limpio. Sí sirve para la base de demostración y para probar
-- Swagger con datos reales.
--
-- Escenario: ayer (25-nov-2026) hubo una caja con 7 ventas, y hoy todavía
-- no se ha abierto ninguna. Así, la primera apertura de hoy ejerce el
-- reinicio de preparados (RN-10). Los valores se explican abajo para poder
-- comprobar los reportes a mano.
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- Ingresos de stock (ayer)
-- ---------------------------------------------------------------------
INSERT INTO ingresos_stock
  (id, producto_id, tipo, cantidad, costo_unitario, proveedor, fecha_vencimiento, usuario_id, creado_en)
VALUES
  (1, 5,  'tanda',     20, NULL,    NULL,                        NULL,         3, '2026-11-25 06:30:00'),
  (2, 3,  'tanda',     30, NULL,    NULL,                        NULL,         3, '2026-11-25 06:31:00'),
  (3, 4,  'tanda',     20, NULL,    NULL,                        NULL,         3, '2026-11-25 06:32:00'),
  (4, 10, 'tanda',     24, NULL,    NULL,                        NULL,         3, '2026-11-25 06:33:00'),
  (5, 9,  'proveedor', 24, 1800.00, 'Distribuidora La Esquina',  '2027-03-01', 2, '2026-11-25 07:10:00');

-- ---------------------------------------------------------------------
-- Caja de ayer: cerrada con un faltante de 600
-- esperado = base 200.000 + efectivo de ventas pagadas
--          = 200.000 + 5.600 + 5.500 + 9.500 + 70.000 = 290.600
-- (la venta 4 está anulada y no cuenta; Nequi, Bre-B y Daviplata no son efectivo)
-- ---------------------------------------------------------------------
INSERT INTO cajas
  (id, estado, base_inicial, usuario_apertura_id, abierta_en, usuario_cierre_id, cerrada_en,
   efectivo_esperado, efectivo_contado, diferencia)
VALUES
  (1, 'cerrada', 200000.00, 2, '2026-11-25 06:00:00', 2, '2026-11-25 19:00:00',
   290600.00, 290000.00, -600.00);

-- ---------------------------------------------------------------------
-- Encargos: 1 reclamado (ayer), 2 en espera, 3 listo con saldo cero
-- ---------------------------------------------------------------------
INSERT INTO pedidos_encargo
  (id, nombre_cliente, telefono, producto_id, nota, entrega_en, precio_total, abono, estado, usuario_id, creado_en)
VALUES
  (1, 'María Gómez', '3001234567', 6, 'Tres leches, mensaje: Feliz cumpleaños Ana', '2026-11-25 16:30:00', 120000.00, 50000.00, 'reclamado', 2, '2026-11-20 10:00:00'),
  (2, 'Carlos Ruiz', '3109876543', 6, 'Chocolate sin nueces',                        '2026-11-28 15:00:00',  90000.00, 30000.00, 'en_espera', 2, '2026-11-24 12:00:00'),
  (3, 'Laura Pérez', NULL,         6, 'Pastel pequeño de vainilla',                  '2026-11-27 10:00:00',  60000.00, 60000.00, 'listo',     2, '2026-11-25 09:30:00');

-- ---------------------------------------------------------------------
-- Ventas de ayer (todas en la caja 1)
--   1 mesa 0  pagada   5.600  pan x4 + café para llevar x2, efectivo con vuelto
--   2 mesa 3  pagada  10.500  pago mixto efectivo + Nequi
--   3 mesa 0  pagada  45.000  pastel por libra x1,5 (cantidad decimal), Bre-B
--   4 mesa 1  ANULADA  7.000  anulada por el administrador el mismo día
--   5 mesa 0  pagada   9.500  empanadas + gaseosas, efectivo
--   6 mesa 2  pagada  13.200  pandebono + café en mesa, Daviplata
--   7 mesa 0  pagada  70.000  saldo del encargo 1 (120.000 - abono 50.000)
-- Total de ventas pagadas: 153.800
-- ---------------------------------------------------------------------
INSERT INTO ventas
  (id, mesa, estado, total, encargo_id, caja_id, usuario_id, creado_en, pagado_en, anulada_por, anulada_en, motivo_anulacion)
VALUES
  (1, 0, 'pagada',   5600.00, NULL, 1, 2, '2026-11-25 08:15:00', '2026-11-25 08:15:00', NULL, NULL, NULL),
  (2, 3, 'pagada',  10500.00, NULL, 1, 2, '2026-11-25 09:00:00', '2026-11-25 09:40:00', NULL, NULL, NULL),
  (3, 0, 'pagada',  45000.00, NULL, 1, 2, '2026-11-25 11:20:00', '2026-11-25 11:20:00', NULL, NULL, NULL),
  (4, 1, 'anulada',  7000.00, NULL, 1, 2, '2026-11-25 12:10:00', '2026-11-25 12:15:00', 1, '2026-11-25 12:40:00', 'Pedido equivocado: el cliente pidió empanadas'),
  (5, 0, 'pagada',   9500.00, NULL, 1, 2, '2026-11-25 13:05:00', '2026-11-25 13:05:00', NULL, NULL, NULL),
  (6, 2, 'pagada',  13200.00, NULL, 1, 2, '2026-11-25 15:30:00', '2026-11-25 16:00:00', NULL, NULL, NULL),
  (7, 0, 'pagada',  70000.00, 1,    1, 2, '2026-11-25 16:45:00', '2026-11-25 16:45:00', NULL, NULL, NULL);

INSERT INTO detalle_venta (venta_id, producto_id, cantidad, precio_unitario, subtotal) VALUES
  (1, 5,  4.000,   500.00,   2000.00),
  (1, 2,  2.000,  1800.00,   3600.00),
  (2, 1,  2.000,  1500.00,   3000.00),
  (2, 3,  2.000,  1500.00,   3000.00),
  (2, 8,  1.000,  4500.00,   4500.00),
  (3, 7,  1.500, 30000.00,  45000.00),
  (4, 4,  3.000,  1500.00,   4500.00),
  (4, 9,  1.000,  2500.00,   2500.00),
  (5, 3,  3.000,  1500.00,   4500.00),
  (5, 9,  2.000,  2500.00,   5000.00),
  (6, 10, 4.000,  1800.00,   7200.00),
  (6, 1,  4.000,  1500.00,   6000.00),
  (7, 6,  1.000, 70000.00,  70000.00);

INSERT INTO pagos (venta_id, metodo, monto, recibido, vuelto, referencia, usuario_id) VALUES
  (1, 'efectivo',  5600.00,  10000.00,  4400.00, NULL,        2),
  (2, 'efectivo',  5500.00,   6000.00,   500.00, NULL,        2),
  (2, 'nequi',     5000.00,      NULL,     0.00, 'NEQ-8841',  2),
  (3, 'bre_b',    45000.00,      NULL,     0.00, 'BREB-2231', 2),
  (4, 'efectivo',  7000.00,   7000.00,     0.00, NULL,        2),
  (5, 'efectivo',  9500.00,  10000.00,   500.00, NULL,        2),
  (6, 'daviplata',13200.00,      NULL,     0.00, 'DAV-5530',  2),
  (7, 'efectivo', 70000.00, 100000.00, 30000.00, NULL,        2);

-- ---------------------------------------------------------------------
-- Movimientos de stock (la venta 7 es de encargo: no mueve stock)
-- ---------------------------------------------------------------------
INSERT INTO movimientos_stock
  (producto_id, tipo, cantidad, venta_id, ingreso_id, usuario_id, nota, creado_en)
VALUES
  (5,  'ingreso',    20, NULL, 1,    3, NULL, '2026-11-25 06:30:00'),
  (3,  'ingreso',    30, NULL, 2,    3, NULL, '2026-11-25 06:31:00'),
  (4,  'ingreso',    20, NULL, 3,    3, NULL, '2026-11-25 06:32:00'),
  (10, 'ingreso',    24, NULL, 4,    3, NULL, '2026-11-25 06:33:00'),
  (9,  'ingreso',    24, NULL, 5,    2, NULL, '2026-11-25 07:10:00'),
  (5,  'venta',      -4, 1,    NULL, 2, NULL, '2026-11-25 08:15:00'),
  (3,  'venta',      -2, 2,    NULL, 2, NULL, '2026-11-25 09:00:00'),
  (4,  'venta',      -3, 4,    NULL, 2, NULL, '2026-11-25 12:10:00'),
  (9,  'venta',      -1, 4,    NULL, 2, NULL, '2026-11-25 12:10:00'),
  (4,  'anulacion',   3, 4,    NULL, 1, 'Anulación de la venta 4', '2026-11-25 12:40:00'),
  (9,  'anulacion',   1, 4,    NULL, 1, 'Anulación de la venta 4', '2026-11-25 12:40:00'),
  (3,  'venta',      -3, 5,    NULL, 2, NULL, '2026-11-25 13:05:00'),
  (9,  'venta',      -2, 5,    NULL, 2, NULL, '2026-11-25 13:05:00'),
  (10, 'venta',      -4, 6,    NULL, 2, NULL, '2026-11-25 15:30:00'),
  (9,  'ajuste',    -17, NULL, NULL, 1, 'Conteo físico: caja de gaseosas rota', '2026-11-25 17:30:00');

-- El stock se calcula desde los movimientos para que coincida siempre (RNF-23).
-- Resultado esperado: Pan 16, Empanada 25, Papa rellena 20, Pandebono 20,
-- Gaseosa 5 (en alerta: umbral 6). Los productos por estado quedan en 0.
UPDATE productos p
   SET p.stock = (SELECT COALESCE(SUM(m.cantidad), 0)
                    FROM movimientos_stock m
                   WHERE m.producto_id = p.id);
