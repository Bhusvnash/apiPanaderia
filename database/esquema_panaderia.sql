-- =====================================================================
-- esquema_panaderia.sql
-- API REST para panadería, cafetería y pastelería · Proyecto ADSO · SENA
-- Borrador 0.4 corregido (MVP) · 26 de noviembre de 2026
--
-- Motor: MySQL 5.7.8+ / 8.0 o MariaDB 10.2.3+ (alwaysData; confirmar versión
--        en el hito 0). InnoDB · utf8mb4. Probado en MariaDB 10.11.
--        Usa columnas generadas virtuales con índice UNIQUE (dos reglas de
--        unicidad condicionada) y restricciones CHECK.
-- Uso: seleccionar la base de datos del hosting y ejecutar este script
--      completo (no crea la base; el hosting ya entrega una).
--      Los datos de movimiento para demostración están aparte, en
--      datos_prueba.sql (opcional; ejecutarlo DESPUÉS de este script).
--
-- Notas de diseño
--  * Tablas: usuarios, productos, ingresos_stock, cajas, pedidos_encargo,
--    ventas, detalle_venta, pagos, movimientos_stock (Borrador 0.4, sec. 6).
--  * Nada se borra: productos y usuarios usan "activo"; ventas se anulan.
--  * productos.producto_base_id: NULL significa que el producto es su
--    propia base. Las variantes (café para llevar, pastel por libra, ...)
--    apuntan al producto base. Un solo nivel: el producto base no puede
--    tener a su vez un producto base (lo valida la API, RN-21).
--    Los reportes agrupan por COALESCE(producto_base_id, id).
--  * Las restricciones CHECK se aplican en MySQL 8.0.16+ y MariaDB 10.2+;
--    en MySQL 5.7 se aceptan pero se ignoran. La API debe validar siempre
--    precios, stock, mesa 0 a 5 y cantidades: la base es la segunda defensa.
--  * Unicidad condicionada con columna generada: cajas.abierta_unica impide
--    dos cajas abiertas a la vez (RN-08) y ventas.encargo_vigente_id impide
--    dos ventas vigentes (no anuladas) para el mismo encargo (RN-29). Los
--    duplicados fallan con error 1062 (la API lo traduce a 409). Las
--    transiciones de estado se siguen validando en la API.
--  * Inventario solo en unidades enteras: los productos por peso (kg, lb)
--    se controlan por estado, no por stock (B-7); ver ck_productos_stock_und.
--  * Una venta con encargo_id cobra solo el saldo de ese encargo; sin
--    encargo_id es de mostrador. No existe columna "origen".
--  * Las fechas son DATETIME en hora local: la API debe fijar la zona
--    horaria de la conexión (SET time_zone = '-05:00').
--  * Fechas: ventas, ingresos_stock, movimientos_stock y pedidos_encargo
--    llevan creado_en, porque alimentan los reportes, la bitácora de stock
--    y el orden de registro de los encargos. El resto de las tablas no
--    guarda fechas de auditoría.
-- =====================================================================

SET NAMES utf8mb4;

-- Solo en desarrollo: descomentar para reiniciar el esquema. Destruye datos.
-- SET FOREIGN_KEY_CHECKS = 0;
-- DROP TABLE IF EXISTS movimientos_stock, pagos, detalle_venta, ventas,
--   pedidos_encargo, cajas, ingresos_stock, productos, usuarios;
-- SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
-- usuarios: sin correo; contraseña con password_hash() de PHP
-- ---------------------------------------------------------------------
CREATE TABLE usuarios (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  nombre_usuario VARCHAR(50)  NOT NULL,
  password_hash  VARCHAR(255) NOT NULL,
  rol            ENUM('administrador','empleado','panadero') NOT NULL,
  activo         TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_usuarios_nombre_usuario (nombre_usuario),
  CONSTRAINT ck_usuarios_activo CHECK (activo IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- productos
--  tipo_control 'stock'  : stock numérico (pan, fritos); la venta descuenta.
--  tipo_control 'estado' : solo disponible/agotado (pasteles, bebidas).
--  es_preparado          : se reinicia a cero al abrir la primera caja del
--                          día o a petición explícita (pan, fritos; RN-10).
--  umbral_alerta         : NULL = el producto no genera alerta de stock bajo.
--  stock                 : solo cambia por movimientos_stock (RN-22, RN-25).
-- ---------------------------------------------------------------------
CREATE TABLE productos (
  id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  nombre           VARCHAR(100)  NOT NULL,
  categoria        VARCHAR(40)   NOT NULL,
  producto_base_id INT UNSIGNED  NULL,
  precio           DECIMAL(12,2) NOT NULL,
  unidad           ENUM('und','kg','lb')          NOT NULL DEFAULT 'und',
  modalidad        ENUM('mesa','llevar','ambas')  NOT NULL DEFAULT 'ambas',
  tipo_control     ENUM('stock','estado')         NOT NULL DEFAULT 'estado',
  stock            INT           NOT NULL DEFAULT 0,
  disponible       TINYINT(1)    NOT NULL DEFAULT 1,
  es_preparado     TINYINT(1)    NOT NULL DEFAULT 0,
  umbral_alerta    INT UNSIGNED  NULL,
  activo           TINYINT(1)    NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_productos_nombre (nombre),
  KEY idx_productos_base (producto_base_id),
  KEY idx_productos_activo_categoria (activo, categoria),
  CONSTRAINT fk_productos_base FOREIGN KEY (producto_base_id) REFERENCES productos (id),
  CONSTRAINT ck_productos_precio CHECK (precio >= 0),
  CONSTRAINT ck_productos_stock CHECK (stock >= 0),
  CONSTRAINT ck_productos_activo CHECK (activo IN (0,1)),
  CONSTRAINT ck_productos_disponible CHECK (disponible IN (0,1)),
  CONSTRAINT ck_productos_preparado CHECK (es_preparado IN (0,1)),
  CONSTRAINT ck_productos_stock_und CHECK (tipo_control = 'estado' OR unidad = 'und')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- ingresos_stock: camión de proveedor o tanda de preparados.
-- Costo, proveedor y vencimiento son opcionales e informativos.
-- ---------------------------------------------------------------------
CREATE TABLE ingresos_stock (
  id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  producto_id       INT UNSIGNED  NOT NULL,
  tipo              ENUM('proveedor','tanda') NOT NULL,
  cantidad          INT UNSIGNED  NOT NULL,
  costo_unitario    DECIMAL(12,2) NULL,
  proveedor         VARCHAR(100)  NULL,
  fecha_vencimiento DATE          NULL,
  usuario_id        INT UNSIGNED  NOT NULL,
  creado_en         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ingresos_producto (producto_id, creado_en),
  KEY idx_ingresos_vencimiento (fecha_vencimiento),
  CONSTRAINT fk_ingresos_producto FOREIGN KEY (producto_id) REFERENCES productos (id),
  CONSTRAINT fk_ingresos_usuario  FOREIGN KEY (usuario_id)  REFERENCES usuarios (id),
  CONSTRAINT ck_ingresos_cantidad CHECK (cantidad > 0),
  CONSTRAINT ck_ingresos_costo CHECK (costo_unitario IS NULL OR costo_unitario >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- cajas: base inicial de COP 200.000 por defecto; arqueo al cierre.
-- efectivo_esperado = base + pagos (monto) en efectivo de ventas pagadas.
-- abierta_unica vale 1 mientras la caja está abierta y NULL cuando está
-- cerrada; su UNIQUE impide dos cajas abiertas a la vez (varias NULL sí).
-- ---------------------------------------------------------------------
CREATE TABLE cajas (
  id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  estado              ENUM('abierta','cerrada') NOT NULL DEFAULT 'abierta',
  base_inicial        DECIMAL(12,2) NOT NULL DEFAULT 200000.00,
  usuario_apertura_id INT UNSIGNED  NOT NULL,
  abierta_en          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  usuario_cierre_id   INT UNSIGNED  NULL,
  cerrada_en          DATETIME      NULL DEFAULT NULL,
  efectivo_esperado   DECIMAL(12,2) NULL,
  efectivo_contado    DECIMAL(12,2) NULL,
  diferencia          DECIMAL(12,2) NULL,
  abierta_unica       TINYINT GENERATED ALWAYS AS (IF(estado = 'abierta', 1, NULL)) VIRTUAL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cajas_una_abierta (abierta_unica),
  KEY idx_cajas_estado (estado),
  KEY idx_cajas_abierta_en (abierta_en),
  CONSTRAINT fk_cajas_apertura FOREIGN KEY (usuario_apertura_id) REFERENCES usuarios (id),
  CONSTRAINT fk_cajas_cierre   FOREIGN KEY (usuario_cierre_id)   REFERENCES usuarios (id),
  CONSTRAINT ck_cajas_base CHECK (base_inicial >= 0),
  CONSTRAINT ck_cajas_montos CHECK ((efectivo_esperado IS NULL OR efectivo_esperado >= 0)
                                AND (efectivo_contado IS NULL OR efectivo_contado >= 0)),
  CONSTRAINT ck_cajas_abierta CHECK (estado <> 'abierta' OR (
        usuario_cierre_id IS NULL AND cerrada_en IS NULL AND efectivo_esperado IS NULL
        AND efectivo_contado IS NULL AND diferencia IS NULL)),
  CONSTRAINT ck_cajas_cerrada CHECK (estado <> 'cerrada' OR (
        usuario_cierre_id IS NOT NULL AND cerrada_en IS NOT NULL AND cerrada_en >= abierta_en
        AND efectivo_esperado IS NOT NULL AND efectivo_contado IS NOT NULL
        AND diferencia IS NOT NULL AND diferencia = efectivo_contado - efectivo_esperado))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- pedidos_encargo (repostería). El abono es solo informativo y nunca
-- pasa por caja; al reclamar, la API crea una venta por el saldo.
-- ---------------------------------------------------------------------
CREATE TABLE pedidos_encargo (
  id             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  nombre_cliente VARCHAR(100)  NOT NULL,
  telefono       VARCHAR(20)   NULL,
  producto_id    INT UNSIGNED  NOT NULL,
  nota           TEXT          NULL,
  entrega_en     DATETIME      NOT NULL,
  precio_total   DECIMAL(12,2) NOT NULL,
  abono          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  estado         ENUM('en_espera','listo','reclamado','cancelado') NOT NULL DEFAULT 'en_espera',
  usuario_id     INT UNSIGNED  NOT NULL,
  creado_en      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_encargos_estado_entrega (estado, entrega_en),
  CONSTRAINT fk_encargos_producto FOREIGN KEY (producto_id) REFERENCES productos (id),
  CONSTRAINT fk_encargos_usuario  FOREIGN KEY (usuario_id)  REFERENCES usuarios (id),
  CONSTRAINT ck_encargos_montos CHECK (precio_total >= 0 AND abono >= 0 AND abono <= precio_total)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- ventas: mesa 0 = para llevar, 1 a 5 = mesas. Toda venta pertenece a
-- una caja. Una venta con encargo_id cobra solo el saldo de ese encargo;
-- sin encargo_id es de mostrador. encargo_vigente_id es encargo_id mientras
-- la venta no esté anulada (NULL si lo está): su UNIQUE impide cobrar un
-- encargo dos veces, pero permite volver a cobrarlo si la venta se anuló.
-- ---------------------------------------------------------------------
CREATE TABLE ventas (
  id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  mesa             TINYINT UNSIGNED NOT NULL,
  estado           ENUM('pendiente','pagada','anulada') NOT NULL DEFAULT 'pendiente',
  total            DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  encargo_id       INT UNSIGNED  NULL,
  caja_id          INT UNSIGNED  NOT NULL,
  usuario_id       INT UNSIGNED  NOT NULL,
  creado_en        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  pagado_en        DATETIME      NULL DEFAULT NULL,
  anulada_por      INT UNSIGNED  NULL,
  anulada_en       DATETIME      NULL DEFAULT NULL,
  motivo_anulacion VARCHAR(200)  NULL,
  encargo_vigente_id INT UNSIGNED GENERATED ALWAYS AS (IF(estado <> 'anulada', encargo_id, NULL)) VIRTUAL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ventas_encargo_vigente (encargo_vigente_id),
  KEY idx_ventas_encargo (encargo_id),
  KEY idx_ventas_caja_estado (caja_id, estado),
  KEY idx_ventas_estado_mesa (estado, mesa),
  KEY idx_ventas_creado_en (creado_en),
  CONSTRAINT fk_ventas_encargo FOREIGN KEY (encargo_id)  REFERENCES pedidos_encargo (id),
  CONSTRAINT fk_ventas_caja    FOREIGN KEY (caja_id)     REFERENCES cajas (id),
  CONSTRAINT fk_ventas_usuario FOREIGN KEY (usuario_id)  REFERENCES usuarios (id),
  CONSTRAINT fk_ventas_anulada FOREIGN KEY (anulada_por) REFERENCES usuarios (id),
  CONSTRAINT ck_ventas_mesa  CHECK (mesa BETWEEN 0 AND 5),
  CONSTRAINT ck_ventas_total CHECK (total >= 0),
  CONSTRAINT ck_ventas_pagada CHECK (estado <> 'pagada' OR pagado_en IS NOT NULL),
  CONSTRAINT ck_ventas_pendiente CHECK (estado <> 'pendiente' OR pagado_en IS NULL),
  CONSTRAINT ck_ventas_anulada CHECK (
        (estado = 'anulada' AND anulada_por IS NOT NULL AND anulada_en IS NOT NULL
         AND motivo_anulacion IS NOT NULL AND CHAR_LENGTH(TRIM(motivo_anulacion)) > 0)
     OR (estado <> 'anulada' AND anulada_por IS NULL AND anulada_en IS NULL
         AND motivo_anulacion IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- detalle_venta: el precio se copia al vender (no hay historial de
-- precios); la cantidad es decimal para los pasteles por peso.
-- ---------------------------------------------------------------------
CREATE TABLE detalle_venta (
  id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  venta_id        INT UNSIGNED  NOT NULL,
  producto_id     INT UNSIGNED  NOT NULL,
  cantidad        DECIMAL(10,3) NOT NULL,
  precio_unitario DECIMAL(12,2) NOT NULL,
  subtotal        DECIMAL(14,2) NOT NULL,
  PRIMARY KEY (id),
  KEY idx_detalle_venta (venta_id),
  KEY idx_detalle_producto (producto_id),
  CONSTRAINT fk_detalle_venta    FOREIGN KEY (venta_id)    REFERENCES ventas (id),
  CONSTRAINT fk_detalle_producto FOREIGN KEY (producto_id) REFERENCES productos (id),
  CONSTRAINT ck_detalle_cantidad CHECK (cantidad > 0),
  CONSTRAINT ck_detalle_precio   CHECK (precio_unitario >= 0),
  CONSTRAINT ck_detalle_subtotal CHECK (subtotal >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- pagos: varios por venta (pago mixto). monto es lo aplicado a la venta;
-- recibido y vuelto solo se usan en efectivo. La referencia es opcional.
-- ---------------------------------------------------------------------
CREATE TABLE pagos (
  id         INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  venta_id   INT UNSIGNED  NOT NULL,
  metodo     ENUM('efectivo','bre_b','nequi','daviplata') NOT NULL,
  monto      DECIMAL(12,2) NOT NULL,
  recibido   DECIMAL(12,2) NULL,
  vuelto     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  referencia VARCHAR(50)   NULL,
  usuario_id INT UNSIGNED  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_pagos_venta (venta_id),
  KEY idx_pagos_metodo (metodo),
  CONSTRAINT fk_pagos_venta   FOREIGN KEY (venta_id)   REFERENCES ventas (id),
  CONSTRAINT fk_pagos_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id),
  CONSTRAINT ck_pagos_monto CHECK (monto > 0),
  CONSTRAINT ck_pagos_efectivo CHECK (metodo = 'efectivo' OR (recibido IS NULL AND vuelto = 0)),
  CONSTRAINT ck_pagos_recibido CHECK (recibido IS NULL OR recibido >= monto),
  CONSTRAINT ck_pagos_vuelto CHECK (vuelto >= 0 AND vuelto = COALESCE(recibido, monto) - monto)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- movimientos_stock: bitácora del stock. cantidad lleva signo
-- (venta y reinicio restan; ingreso y anulacion suman; ajuste, ambos).
-- Signo: venta y reinicio negativos; ingreso y anulacion positivos; ajuste
-- distinto de cero. venta y anulacion exigen venta_id; ingreso exige
-- ingreso_id; ajuste y reinicio no llevan ninguno de los dos.
-- El movimiento 'reinicio' solo se genera en la primera apertura de caja
-- del día o a petición explícita (RN-10).
-- La merma no se registra: el reinicio es el único rastro del sobrante.
-- ---------------------------------------------------------------------
CREATE TABLE movimientos_stock (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  producto_id INT UNSIGNED NOT NULL,
  tipo        ENUM('venta','ingreso','ajuste','anulacion','reinicio') NOT NULL,
  cantidad    INT          NOT NULL,
  venta_id    INT UNSIGNED NULL,
  ingreso_id  INT UNSIGNED NULL,
  usuario_id  INT UNSIGNED NOT NULL,
  nota        VARCHAR(200) NULL,
  creado_en   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_mov_producto (producto_id, creado_en),
  KEY idx_mov_venta (venta_id),
  CONSTRAINT fk_mov_producto FOREIGN KEY (producto_id) REFERENCES productos (id),
  CONSTRAINT fk_mov_venta    FOREIGN KEY (venta_id)    REFERENCES ventas (id),
  CONSTRAINT fk_mov_ingreso  FOREIGN KEY (ingreso_id)  REFERENCES ingresos_stock (id),
  CONSTRAINT fk_mov_usuario  FOREIGN KEY (usuario_id)  REFERENCES usuarios (id),
  CONSTRAINT ck_mov_cantidad CHECK (cantidad <> 0),
  CONSTRAINT ck_mov_origen CHECK (
        (tipo IN ('venta','anulacion') AND venta_id IS NOT NULL AND ingreso_id IS NULL)
     OR (tipo = 'ingreso' AND ingreso_id IS NOT NULL AND venta_id IS NULL)
     OR (tipo IN ('ajuste','reinicio') AND venta_id IS NULL AND ingreso_id IS NULL)),
  CONSTRAINT ck_mov_signo CHECK (
        (tipo IN ('venta','reinicio') AND cantidad < 0)
     OR (tipo IN ('ingreso','anulacion') AND cantidad > 0)
     OR tipo = 'ajuste')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- DATOS BASE (borrar o cambiar las contraseñas antes de producción)
-- =====================================================================

-- Un usuario por rol. Contraseñas de prueba (hashes verificados):
--   admin    / Admin2026*
--   empleado / Empleado2026*
--   panadero / Panadero2026*
INSERT INTO usuarios (id, nombre_usuario, password_hash, rol) VALUES
  (1, 'admin',    '$2y$10$J9kM6oVQ.ALmcK7RawEPcuiX6kztuU5YXFC3AP5oPI5kVG7aRSSeu', 'administrador'),
  (2, 'empleado', '$2y$10$Ac9cfHEAJYDq1jeUb5jndezTy6P6Y41wA7KkqyI05y82qmuxV.68S', 'empleado'),
  (3, 'panadero', '$2y$10$UJeaExHs7NQ74L1C4hRfrul29Dhiq/rJTYPklPGWwkbS.Gn7eV6LW', 'panadero');

-- Catálogo que ejercita cada patrón del modelo. Los precios son de prueba,
-- salvo el café (1.500 en mesa, 1.800 para llevar). El stock inicial es 0:
-- solo cambia por movimientos.
--   1-2  variante mesa/llevar (2 apunta a 1)        estado
--   3-5  preparados con stock (5 tiene umbral)      stock, es_preparado
--   6-7  pastel por kilo y por libra (7 apunta a 6) estado, cantidad decimal
--   8    porción de pastel                          estado
--   9    producto de camión con umbral              stock, no preparado
--   10   preparado sin umbral                       stock, es_preparado
--   11   producto inactivo (no se puede vender)
INSERT INTO productos
  (id, nombre, categoria, producto_base_id, precio, unidad, modalidad, tipo_control, es_preparado, umbral_alerta, activo)
VALUES
  (1,  'Café en mesa',      'Bebidas',    NULL,   1500.00, 'und', 'mesa',   'estado', 0, NULL, 1),
  (2,  'Café para llevar',  'Bebidas',    1,      1800.00, 'und', 'llevar', 'estado', 0, NULL, 1),
  (3,  'Empanada',          'Fritos',     NULL,   1500.00, 'und', 'ambas',  'stock',  1, NULL, 1),
  (4,  'Papa rellena',      'Fritos',     NULL,   1500.00, 'und', 'ambas',  'stock',  1, NULL, 1),
  (5,  'Pan',               'Panadería',  NULL,    500.00, 'und', 'ambas',  'stock',  1, 15,   1),
  (6,  'Pastel por kilo',   'Pasteles',   NULL,  60000.00, 'kg',  'ambas',  'estado', 0, NULL, 1),
  (7,  'Pastel por libra',  'Pasteles',   6,     30000.00, 'lb',  'ambas',  'estado', 0, NULL, 1),
  (8,  'Porción de pastel', 'Pasteles',   NULL,   4500.00, 'und', 'ambas',  'estado', 0, NULL, 1),
  (9,  'Gaseosa',           'Bebidas',    NULL,   2500.00, 'und', 'ambas',  'stock',  0, 6,    1),
  (10, 'Pandebono',         'Panadería',  NULL,   1800.00, 'und', 'ambas',  'stock',  1, NULL, 1),
  (11, 'Buñuelo',           'Fritos',     NULL,   1200.00, 'und', 'ambas',  'stock',  1, NULL, 0);
