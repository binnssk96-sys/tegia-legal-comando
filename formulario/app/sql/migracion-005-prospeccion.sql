-- Migración 005 (09/12/2026): prospección 1 a 1 desde info@tegia-legal.com (centro de comandos, fase 3).
-- Bases de la Cámara de Comercio (dato público del registro mercantil), comunicaciones con cada correo,
-- plantillas con aprobación y tandas que no salen sin la aprobación de la administradora.

-- Autorizaciones que no vienen de una consulta del sitio (p. ej. un prospecto que respondió que sí quiere recibir contenidos).
ALTER TABLE autorizaciones
  MODIFY consulta_id BIGINT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS prospectos (
  id                  INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
  empresa             VARCHAR(200)    NOT NULL,
  nit                 VARCHAR(30)     NULL,
  correo              VARCHAR(254)    NOT NULL,
  contacto            VARCHAR(150)    NULL,      -- representante legal u otra persona de contacto
  cargo               VARCHAR(100)    NULL,
  telefono            VARCHAR(40)     NULL,
  ciudad              VARCHAR(80)     NULL,
  sector              VARCHAR(150)    NULL,      -- actividad o código CIIU
  origen              VARCHAR(20)     NOT NULL DEFAULT 'camara',
  origen_detalle      VARCHAR(200)    NULL,      -- p. ej. Cámara de Comercio Aburrá Sur, archivo de noviembre 2026
  lote                VARCHAR(40)     NULL,      -- importación de la que vino
  estado              VARCHAR(20)     NOT NULL DEFAULT 'nuevo',
  responsable_id      INT UNSIGNED    NULL,
  proximo_seguimiento DATE            NULL,
  notas_cifradas      TEXT            NULL,
  contacto_id         BIGINT UNSIGNED NULL,      -- suscriptor (si aceptó recibir contenidos)
  cliente_id          BIGINT UNSIGNED NULL,      -- si se volvió cliente
  creado_por          INT UNSIGNED    NULL,
  creado_en           DATETIME        NOT NULL,
  actualizado_en      DATETIME        NOT NULL,
  UNIQUE KEY uq_prospectos_correo (correo),
  KEY ix_prospectos_estado (estado),
  KEY ix_prospectos_seguimiento (proximo_seguimiento),
  KEY ix_prospectos_lote (lote)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plantillas_prospeccion (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clave          VARCHAR(40)  NOT NULL,
  nombre         VARCHAR(120) NOT NULL,
  asunto         VARCHAR(200) NOT NULL,
  cuerpo         TEXT         NOT NULL,
  estado         VARCHAR(20)  NOT NULL DEFAULT 'borrador',   -- borrador | aprobada
  aprobada_por   INT UNSIGNED NULL,
  aprobada_en    DATETIME     NULL,
  actualizado_en DATETIME     NOT NULL,
  UNIQUE KEY uq_plantillas_clave (clave)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS comunicaciones (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  prospecto_id  INT UNSIGNED    NULL,
  correo        VARCHAR(254)    NOT NULL,
  direccion     VARCHAR(10)     NOT NULL,        -- enviado | recibido | nota
  tipo          VARCHAR(30)     NOT NULL,        -- primer_contacto, seguimiento_1, respuesta, llamada, reunion, nota, rebote
  comercial     TINYINT(1)      NOT NULL DEFAULT 0,
  asunto        VARCHAR(250)    NULL,
  plantilla_id  INT UNSIGNED    NULL,
  estado        VARCHAR(20)     NOT NULL,        -- por_aprobar | programado | enviado | fallido | cancelado | registrado
  tanda         VARCHAR(40)     NULL,
  programado_en DATETIME        NULL,
  ocurrido_en   DATETIME        NULL,
  message_id    VARCHAR(250)    NULL,
  texto_cifrado MEDIUMTEXT      NULL,
  intentos      INT             NOT NULL DEFAULT 0,
  usuario_id    INT UNSIGNED    NULL,
  aprobada_por  INT UNSIGNED    NULL,
  aprobada_en   DATETIME        NULL,
  creado_en     DATETIME        NOT NULL,
  KEY ix_com_prospecto (prospecto_id),
  KEY ix_com_correo (correo),
  KEY ix_com_estado (estado, programado_en),
  KEY ix_com_tanda (tanda)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Primer contacto: texto aprobado el 06/12/2026 (correo simple + firma). Los seguimientos quedan en borrador.
INSERT IGNORE INTO plantillas_prospeccion (clave, nombre, asunto, cuerpo, estado, aprobada_en, actualizado_en) VALUES
('primer_contacto', 'Primer contacto', 'Reforma laboral: ¿ya revisaron su Reglamento Interno?',
'Buenos días, equipo de {{empresa}}:

Soy María Camila Ramírez, abogada de Tegia Legal, en Envigado. Les escribo porque la reforma laboral (Ley 2466 de 2025) trae cambios que conviene reflejar en el Reglamento Interno de Trabajo y en los contratos, en especial en el debido proceso disciplinario.

Si les sirve, podemos revisar su caso en un diagnóstico sin costo. Basta con responder este correo y les propongo una hora para hablar.

Si prefieren no recibir más mensajes nuestros, respondan "No más correos" y no volveremos a escribirles.

Un saludo,', 'aprobada', UTC_TIMESTAMP(), UTC_TIMESTAMP()),
('seguimiento_1', 'Seguimiento 1 (sin respuesta, 7 días o más)', 'Seguimiento: Reglamento Interno de {{empresa}}',
'Buenos días, equipo de {{empresa}}:

Les escribí la semana pasada sobre la actualización del Reglamento Interno de Trabajo por la Ley 2466 de 2025. Sé que el correo se llena rápido, así que lo resumo: revisamos su reglamento y sus contratos en un diagnóstico sin costo y les decimos qué ajustar.

Si les interesa, respondan este correo y coordinamos una llamada corta.

Si prefieren no recibir más mensajes nuestros, respondan "No más correos" y no volveremos a escribirles.

Un saludo,', 'borrador', NULL, UTC_TIMESTAMP()),
('seguimiento_2', 'Seguimiento 2 (último, 7 días o más)', 'Último mensaje sobre el Reglamento Interno de {{empresa}}',
'Buenos días, equipo de {{empresa}}:

Este es mi último mensaje sobre el Reglamento Interno de Trabajo. Si en algún momento necesitan ayuda con la reforma laboral, contratos o temas corporativos, pueden responder este correo o escribirnos al WhatsApp +57 304 683 0354.

Les deseo un buen cierre de año.

Un saludo,', 'borrador', NULL, UTC_TIMESTAMP());
