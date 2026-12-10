-- Migración 006 (10/12/2026): el CRM pasa a trabajar con flujos de comunicación.
-- Un flujo es una serie de pasos (correo o tarea) con esperas en días. Las empresas se inscriben en tandas que aprueba
-- la administradora. Si la empresa responde, se suscribe, se vuelve cliente o pide no más correos, su flujo se detiene.

CREATE TABLE IF NOT EXISTS flujos (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre         VARCHAR(120) NOT NULL,
  descripcion    VARCHAR(500) NULL,
  estado         VARCHAR(20)  NOT NULL DEFAULT 'borrador',   -- borrador | aprobado | pausado
  aprobado_por   INT UNSIGNED NULL,
  aprobado_en    DATETIME     NULL,
  creado_por     INT UNSIGNED NULL,
  creado_en      DATETIME     NOT NULL,
  actualizado_en DATETIME     NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS flujo_pasos (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  flujo_id       INT UNSIGNED NOT NULL,
  orden          INT          NOT NULL,
  tipo           VARCHAR(10)  NOT NULL,                       -- correo | tarea
  espera_dias    INT          NOT NULL DEFAULT 0,             -- días después del paso anterior
  asunto         VARCHAR(200) NULL,
  cuerpo         TEXT         NULL,
  tarea          VARCHAR(200) NULL,
  actualizado_en DATETIME     NOT NULL,
  KEY ix_pasos_flujo (flujo_id, orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inscripciones (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  flujo_id       INT UNSIGNED    NOT NULL,
  prospecto_id   INT UNSIGNED    NOT NULL,
  estado         VARCHAR(20)     NOT NULL,                    -- por_aprobar | activa | terminada | detenida
  paso_orden     INT             NOT NULL DEFAULT 1,
  esperando_id   BIGINT UNSIGNED NULL,                        -- correo del paso actual que aún no sale
  proximo_en     DATETIME        NULL,
  motivo_fin     VARCHAR(30)     NULL,                        -- completo | respondio | cerrado | cancelada | no_enviado | manual
  tanda          VARCHAR(40)     NULL,
  inscrito_por   INT UNSIGNED    NULL,
  aprobado_por   INT UNSIGNED    NULL,
  aprobado_en    DATETIME        NULL,
  creado_en      DATETIME        NOT NULL,
  actualizado_en DATETIME        NOT NULL,
  UNIQUE KEY uq_inscripcion (flujo_id, prospecto_id),
  KEY ix_insc_estado (estado, proximo_en),
  KEY ix_insc_prospecto (prospecto_id),
  KEY ix_insc_tanda (tanda)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE comunicaciones ADD COLUMN inscripcion_id BIGINT UNSIGNED NULL;

ALTER TABLE comunicaciones ADD COLUMN paso_id INT UNSIGNED NULL;

ALTER TABLE comunicaciones ADD KEY ix_com_inscripcion (inscripcion_id);

-- Flujo inicial con los textos de las plantillas (el primer contacto fue aprobado el 06/12; el flujo queda en borrador
-- hasta que la administradora lo apruebe completo en el panel).
INSERT INTO flujos (nombre, descripcion, estado, creado_en, actualizado_en) VALUES
('Reforma laboral (RIT)', 'Primer contacto sobre el Reglamento Interno de Trabajo y dos seguimientos a quien no responde.', 'borrador', UTC_TIMESTAMP(), UTC_TIMESTAMP());

INSERT INTO flujo_pasos (flujo_id, orden, tipo, espera_dias, asunto, cuerpo, tarea, actualizado_en)
SELECT f.id, 1, 'correo', 0, p.asunto, p.cuerpo, NULL, UTC_TIMESTAMP() FROM flujos f, plantillas_prospeccion p
WHERE f.nombre = 'Reforma laboral (RIT)' AND p.clave = 'primer_contacto';

INSERT INTO flujo_pasos (flujo_id, orden, tipo, espera_dias, asunto, cuerpo, tarea, actualizado_en)
SELECT f.id, 2, 'correo', 7, p.asunto, p.cuerpo, NULL, UTC_TIMESTAMP() FROM flujos f, plantillas_prospeccion p
WHERE f.nombre = 'Reforma laboral (RIT)' AND p.clave = 'seguimiento_1';

INSERT INTO flujo_pasos (flujo_id, orden, tipo, espera_dias, asunto, cuerpo, tarea, actualizado_en)
SELECT f.id, 3, 'correo', 7, p.asunto, p.cuerpo, NULL, UTC_TIMESTAMP() FROM flujos f, plantillas_prospeccion p
WHERE f.nombre = 'Reforma laboral (RIT)' AND p.clave = 'seguimiento_2';

INSERT INTO flujo_pasos (flujo_id, orden, tipo, espera_dias, asunto, cuerpo, tarea, actualizado_en)
SELECT f.id, 4, 'tarea', 3, NULL, NULL, 'Revisar y cerrar: si no respondió, márcala como No interesado o deja una nota', UTC_TIMESTAMP() FROM flujos f
WHERE f.nombre = 'Reforma laboral (RIT)';
