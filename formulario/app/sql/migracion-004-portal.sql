-- Migración 004 (09/12/2026): portal de clientes (https://www.tegialegal.com/portal/).
-- Cada cliente puede tener varias personas con acceso. Ingreso: correo + contraseña + código de 6 dígitos que llega al correo.

-- Si se muestran o no las cuentas de cobro del cliente en su portal (apagado por defecto).
ALTER TABLE clientes
  ADD COLUMN portal_cobros TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS portal_usuarios (
  id                INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
  cliente_id        BIGINT UNSIGNED NOT NULL,
  correo            VARCHAR(254)    NOT NULL,
  nombre            VARCHAR(120)    NOT NULL,
  clave_hash        VARCHAR(255)    NOT NULL DEFAULT '',
  activo            TINYINT(1)      NOT NULL DEFAULT 1,
  invitacion_sha256 CHAR(64)        NULL,      -- enlace para crear o cambiar la contraseña
  invitacion_expira DATETIME        NULL,
  codigo_hmac       CHAR(64)        NULL,      -- código de ingreso enviado por correo (solo su huella)
  codigo_expira     DATETIME        NULL,
  codigo_intentos   INT             NOT NULL DEFAULT 0,
  creado_por        INT UNSIGNED    NULL,
  creado_en         DATETIME        NOT NULL,
  ultimo_ingreso    DATETIME        NULL,
  UNIQUE KEY uq_portal_correo (correo),
  KEY ix_portal_cliente (cliente_id),
  CONSTRAINT fk_portal_cliente FOREIGN KEY (cliente_id) REFERENCES clientes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
