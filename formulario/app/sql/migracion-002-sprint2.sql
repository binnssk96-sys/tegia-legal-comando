-- Migración 002 (Sprint 2, 01/12/2026): secuencia de correos, eventos de SendGrid y panel privado.
-- Se aplica una sola vez sobre la base u533514420_formulario (después de esquema-mysql.sql).

-- Contactos que no deben recibir más correos de marketing (rebote, queja de spam, baja).
ALTER TABLE contactos
  ADD COLUMN suprimido_en DATETIME NULL,
  ADD COLUMN motivo_supresion VARCHAR(30) NULL;

-- Nota interna del equipo sobre la consulta (cifrada como el relato).
ALTER TABLE consultas
  ADD COLUMN nota_cifrada TEXT NULL,
  ADD COLUMN actualizada_en DATETIME NULL;

-- Correos programados de la secuencia (bienvenida, guía, cómo trabajamos, oferta).
CREATE TABLE IF NOT EXISTS envios (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  contacto_id    BIGINT UNSIGNED NOT NULL,
  paso           VARCHAR(30)  NOT NULL,
  comercial      TINYINT(1)   NOT NULL,
  programado_en  DATETIME     NOT NULL,          -- UTC
  estado         VARCHAR(15)  NOT NULL DEFAULT 'pendiente',  -- pendiente | enviado | cancelado | error
  intentos       INT          NOT NULL DEFAULT 0,
  enviado_en     DATETIME     NULL,
  creado_en      DATETIME     NOT NULL,
  UNIQUE KEY uq_envios_paso (contacto_id, paso),
  KEY ix_envios_pendientes (estado, programado_en),
  CONSTRAINT fk_envios_contacto FOREIGN KEY (contacto_id) REFERENCES contactos (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Eventos que reporta SendGrid (entregas, aperturas, clics, rebotes, quejas, bajas). Sin IP ni navegador.
CREATE TABLE IF NOT EXISTS eventos_correo (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  sg_event_id   VARCHAR(100) NOT NULL,
  sg_message_id VARCHAR(150) NULL,
  contacto_id   BIGINT UNSIGNED NULL,
  evento        VARCHAR(30)  NOT NULL,
  categoria     VARCHAR(60)  NULL,
  detalle       VARCHAR(255) NULL,
  ocurrido_en   DATETIME     NOT NULL,
  recibido_en   DATETIME     NOT NULL,
  UNIQUE KEY uq_eventos_sg (sg_event_id),
  KEY ix_eventos_contacto (contacto_id),
  KEY ix_eventos_fecha (ocurrido_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Usuarios del panel. La clave TOTP va cifrada con la clave del formulario.
CREATE TABLE IF NOT EXISTS usuarios_panel (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  correo          VARCHAR(254) NOT NULL,
  nombre          VARCHAR(120) NOT NULL,
  clave_hash      VARCHAR(255) NOT NULL,
  totp_cifrado    TEXT         NOT NULL,
  ultimo_paso_totp BIGINT      NULL,             -- evita reutilizar el mismo código
  creado_en       DATETIME     NOT NULL,
  ultimo_ingreso  DATETIME     NULL,
  UNIQUE KEY uq_usuarios_correo (correo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bitácora de lo que se hace en el panel (quién vio o cambió qué y cuándo).
CREATE TABLE IF NOT EXISTS registro_panel (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  usuario_id  INT UNSIGNED NULL,
  accion      VARCHAR(40)  NOT NULL,
  objeto      VARCHAR(60)  NULL,
  ip_hmac     CHAR(64)     NOT NULL,
  creado_en   DATETIME     NOT NULL,
  KEY ix_registro_fecha (creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
