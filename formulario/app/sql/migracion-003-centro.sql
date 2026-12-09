-- Migración 003 (09/12/2026): centro de comandos, fase 1.
-- Equipo con permisos, clientes, casos, actuaciones, pendientes y cobros. Se aplica una sola vez.
-- Datos con secreto profesional (documento, notas, descripción del caso, actuaciones) van cifrados con la clave del formulario.

-- Usuarios del panel: rol, permisos e invitación por enlace de un solo uso.
-- El usuario que ya existe (la cuenta madre) queda como administradora.
ALTER TABLE usuarios_panel
  ADD COLUMN rol               VARCHAR(10)  NOT NULL DEFAULT 'equipo',   -- admin | equipo
  ADD COLUMN permisos          VARCHAR(200) NOT NULL DEFAULT '',          -- lista separada por comas
  ADD COLUMN activo            TINYINT(1)   NOT NULL DEFAULT 1,
  ADD COLUMN invitacion_sha256 CHAR(64)     NULL,
  ADD COLUMN invitacion_expira DATETIME     NULL;
UPDATE usuarios_panel SET rol = 'admin' WHERE id = (SELECT id FROM (SELECT MIN(id) AS id FROM usuarios_panel) AS primero);

CREATE TABLE IF NOT EXISTS clientes (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tipo             VARCHAR(10)  NOT NULL DEFAULT 'empresa',   -- empresa | persona
  nombre           VARCHAR(200) NOT NULL,
  documento_cifrado TEXT        NULL,                         -- NIT o cédula, cifrado
  correo           VARCHAR(254) NULL,
  telefono         VARCHAR(40)  NULL,
  ciudad           VARCHAR(80)  NULL,
  contacto_id      BIGINT UNSIGNED NULL,                      -- si vino del formulario del sitio
  responsable_id   INT UNSIGNED NULL,
  notas_cifradas   TEXT         NULL,
  estado           VARCHAR(10)  NOT NULL DEFAULT 'activo',    -- activo | inactivo
  creado_en        DATETIME     NOT NULL,
  actualizado_en   DATETIME     NOT NULL,
  KEY ix_clientes_nombre (nombre),
  KEY ix_clientes_responsable (responsable_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS casos (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  cliente_id          BIGINT UNSIGNED NOT NULL,
  titulo              VARCHAR(200) NOT NULL,
  area                VARCHAR(60)  NOT NULL,
  estado              VARCHAR(12)  NOT NULL DEFAULT 'abierto',  -- abierto | en_curso | en_espera | cerrado
  radicado            VARCHAR(60)  NULL,
  descripcion_cifrada TEXT         NULL,
  responsable_id      INT UNSIGNED NULL,
  honorarios_modalidad VARCHAR(20) NULL,                         -- fijo | mensual | por_horas | exito | otro
  honorarios_valor    BIGINT       NULL,                         -- pesos colombianos
  abierto_en          DATE         NOT NULL,
  cerrado_en          DATE         NULL,
  creado_en           DATETIME     NOT NULL,
  actualizado_en      DATETIME     NOT NULL,
  KEY ix_casos_cliente (cliente_id),
  KEY ix_casos_responsable (responsable_id),
  CONSTRAINT fk_casos_cliente FOREIGN KEY (cliente_id) REFERENCES clientes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Personas del equipo que trabajan en un caso (además del responsable).
CREATE TABLE IF NOT EXISTS caso_miembros (
  caso_id    BIGINT UNSIGNED NOT NULL,
  usuario_id INT UNSIGNED    NOT NULL,
  PRIMARY KEY (caso_id, usuario_id),
  KEY ix_miembros_usuario (usuario_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Acciones hechas en el caso. visible_cliente: se mostrará en el portal de clientes (fase 2).
CREATE TABLE IF NOT EXISTS actuaciones (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  caso_id             BIGINT UNSIGNED NOT NULL,
  fecha               DATE         NOT NULL,
  descripcion_cifrada TEXT         NOT NULL,
  visible_cliente     TINYINT(1)   NOT NULL DEFAULT 0,
  usuario_id          INT UNSIGNED NULL,
  creado_en           DATETIME     NOT NULL,
  KEY ix_actuaciones_caso (caso_id, fecha)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pendientes (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  caso_id         BIGINT UNSIGNED NOT NULL,
  titulo          VARCHAR(200) NOT NULL,
  vence_en        DATE         NULL,
  prioridad       VARCHAR(6)   NOT NULL DEFAULT 'normal',   -- alta | normal
  estado          VARCHAR(10)  NOT NULL DEFAULT 'pendiente', -- pendiente | hecho
  responsable_id  INT UNSIGNED NULL,
  visible_cliente TINYINT(1)   NOT NULL DEFAULT 0,
  creado_por      INT UNSIGNED NULL,
  creado_en       DATETIME     NOT NULL,
  hecho_en        DATETIME     NULL,
  KEY ix_pendientes_estado (estado, vence_en),
  KEY ix_pendientes_caso (caso_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cuentas de cobro y pagos. La factura electrónica de la DIAN se emite por fuera; aquí se anota su número en "referencia".
CREATE TABLE IF NOT EXISTS cobros (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  numero      VARCHAR(20)  NOT NULL,
  cliente_id  BIGINT UNSIGNED NOT NULL,
  caso_id     BIGINT UNSIGNED NULL,
  concepto    VARCHAR(200) NOT NULL,
  valor       BIGINT       NOT NULL,
  emitido_en  DATE         NOT NULL,
  vence_en    DATE         NULL,
  estado      VARCHAR(10)  NOT NULL DEFAULT 'pendiente',   -- pendiente | pagado | anulado
  referencia  VARCHAR(40)  NULL,
  creado_por  INT UNSIGNED NULL,
  creado_en   DATETIME     NOT NULL,
  UNIQUE KEY uq_cobros_numero (numero),
  KEY ix_cobros_cliente (cliente_id),
  KEY ix_cobros_estado (estado, vence_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pagos (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  cobro_id       BIGINT UNSIGNED NOT NULL,
  fecha          DATE         NOT NULL,
  valor          BIGINT       NOT NULL,
  medio          VARCHAR(30)  NOT NULL,
  registrado_por INT UNSIGNED NULL,
  creado_en      DATETIME     NOT NULL,
  KEY ix_pagos_cobro (cobro_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
