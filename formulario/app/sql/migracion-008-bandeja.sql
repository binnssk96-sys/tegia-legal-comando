-- Migración 008 (15/12/2026): bandeja de aprobación de los agentes de IA y solicitudes "Pedir a la IA".
-- Los agentes corren como tareas programadas de Claude (plan del usuario, sin API aparte) y solo pueden
-- leer cifras agregadas y dejar borradores aquí. Nada sale sin que la administradora lo apruebe en el panel.

CREATE TABLE IF NOT EXISTS agentes_llaves (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre        VARCHAR(80)  NOT NULL,
  llave_sha256  CHAR(64)     NOT NULL,
  creada_por    INT UNSIGNED NULL,
  creada_en     DATETIME     NOT NULL,
  revocada_en   DATETIME     NULL,
  ultimo_uso    DATETIME     NULL,
  UNIQUE KEY uq_agentes_llave (llave_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bandeja (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tipo           VARCHAR(20)  NOT NULL,                 -- correo | publicacion | respuesta | informe | otro
  canal          VARCHAR(20)  NOT NULL,                 -- correo | instagram | facebook | linkedin | whatsapp | panel
  titulo         VARCHAR(200) NOT NULL,
  asunto         VARCHAR(200) NULL,
  cuerpo         MEDIUMTEXT   NOT NULL,
  nota_agente    TEXT         NULL,                     -- por qué lo propone, en qué se basó
  agente         VARCHAR(60)  NOT NULL,
  llave_id       INT UNSIGNED NULL,
  estado         VARCHAR(20)  NOT NULL DEFAULT 'pendiente',  -- pendiente | cambios | aprobado | publicado | descartado | reemplazado | leido
  comentario     TEXT         NULL,                     -- lo que pidió cambiar la persona que revisa
  solicitud_id   INT UNSIGNED NULL,
  reemplaza_id   INT UNSIGNED NULL,
  flujo_id       INT UNSIGNED NULL,
  fecha_sugerida DATE         NULL,
  destino        VARCHAR(60)  NULL,                     -- qué se hizo al aprobar (p. ej. flujo:3)
  creado_en      DATETIME     NOT NULL,
  decidido_por   INT UNSIGNED NULL,
  decidido_en    DATETIME     NULL,
  KEY ix_bandeja_estado (estado, creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS solicitudes_ia (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tipo         VARCHAR(20)  NOT NULL,
  canal        VARCHAR(20)  NOT NULL,
  pedido       TEXT         NOT NULL,
  flujo_id     INT UNSIGNED NULL,
  estado       VARCHAR(20)  NOT NULL DEFAULT 'abierta',  -- abierta | atendida | cancelada
  creado_por   INT UNSIGNED NOT NULL,
  creado_en    DATETIME     NOT NULL,
  atendida_en  DATETIME     NULL,
  KEY ix_solicitudes_estado (estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS marcas (
  clave          VARCHAR(60)  NOT NULL PRIMARY KEY,
  valor          VARCHAR(200) NOT NULL,
  actualizado_en DATETIME     NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
