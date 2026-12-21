# Plan por sprints — Tegia Legal

Sprints de 2 semanas. Cada sprint cierra con algo usable.
Estados: ✅ hecho · 🔄 en curso · ⏳ pendiente · 👤 depende del usuario
Última actualización: 2026-11-29

## Sprint 0 — Fundaciones (21 nov – 5 dic 2026) ✅ cerrado el 23 nov
- ✅ SendGrid conectado por API (key en el entorno Default).
- ✅ Plan Essentials comprado (cuenta `paid`, cupo 500.000/mes).
- ✅ Correo de prueba en español enviado desde info@ → llegó a bandeja Principal de Gmail.
- ✅ Hostinger confirmado (sitio, DNS y correo) y conectado con el Hostinger Connector.
- ✅ Alias dmarc@tegialegal.com → info@ creado.
- ✅ DMARC fase 1 publicado (`p=none` con reportes).
- ✅ Repositorio GitHub `binnssk96-sys/tegia-legal-comando` creado, con la skill.
- ✅ Skill `tegia-legal` subida a claude.ai (versión del 21 nov, desactualizada).
- ✅ Inventario del sitio actual (docs/inventario-sitio-web.md).
- ✅ Arreglos rápidos de seguridad aplicados (ver docs/inventario-sitio-web.md).
- ✅ WordPress 7.1.5, Astra 4.14.3 y plugins actualizados (2026-11-23).
- ✅ Borrador de textos legales listo para el equipo jurídico: https://claude.ai/artifact/FNwSxVtXXqDgkTspCu7YC5
- ✅ Google Postmaster Tools verificado por el usuario (2026-11-23).
- ✅ API key de SendGrid rotada (nueva "API KEY 2V"; las antiguas borradas).
- ✅ Plan Essentials de 50.000 confirmado por el usuario; la API muestra cupo de 500.000 (el usuario confirmó 50.000 el 24 nov; se planifica con 50.000).
- ✅ Reenvío de mariaramirez@ a tegialegal@gmail.com confirmado (cuenta de la firma).
- ✅ Skill actualizada en claude.ai (23 nov).

## Sprint 1 — Sitio web seguro (7 – 18 dic 2026) 🔄 adelantado desde el 23 nov
- 🔄 Rediseño: borrador `sitio/borrador/v2.html` en iteración (9 rondas, la última el 29 nov: foto, celular y pie); falta aprobación final.
- ✅ Textos legales aprobados por el equipo jurídico (29 nov); 👤 falta traer al repo la versión final del documento.
- ✅ Reconfigurar "Enviar como" de mariaramirez@ en Gmail (SMTP Hostinger) — 29 nov.
- Terminar el rediseño (partir del artefacto https://claude.ai/artifact/9HkGQ9Dqy342r9FWsn868E), en español.
- Formularios seguros: anti-bot, validación servidor, cifrado, casilla de autorización, registro de consentimiento.
- Endurecimiento: ✅ HTTPS/HSTS, ✅ MFA en hPanel (29 nov), ✅ copias de seguridad revisadas (29 nov), ✅ bloqueo de enumeración de usuarios (24 nov); faltan CSP completa y WAF en el sitio nuevo.
- 🔄 Formulario seguro construido e instalado en modo de prueba (25 nov); textos de correos revisados por el usuario (29 nov); falta aprobación jurídica para publicarlo.
- Conectar formulario → base de datos de contactos → correo de bienvenida/acuse por SendGrid.
- Revisar reportes DMARC (desde ~13 dic) y decidir paso a `quarantine`.

## Sprint 2 — Base de datos + flujos de seguimiento (ene 2027) ⏳
- Base de datos de contactos/casos con campo de consentimiento y origen.
- Workflow 1 (describió su caso): acuse inmediato → asignación interna → ofrecer llamada/WhatsApp.
- Workflow 2 (solo suscripción): bienvenida → pedir más info → contenido útil → oferta de llamada.
- Event Webhook de SendGrid → tabla de eventos.
- Inicio del warm-up con contactos existentes y autorizados.

## Sprint 3 — Tableros (ene–feb 2027) ⏳
- Calendario de comunicaciones.
- Tablero de estadísticas con insights y recomendaciones.
- Calendario editorial 2027.

## Sprint 4 — WhatsApp + CRM (feb 2027) ⏳
- WhatsApp Business API con plantillas aprobadas.
- CRM: prospecto → consulta → cliente → caso.

## Sprint 5+ — Centralización (mar 2027 en adelante) ⏳
- Bandejas de correo por cliente/caso; control de casos, plazos, entregables; recordatorios.

## Centro de comandos (adelantado, dic 2026)
- ✅ Fase 1 (09/12): equipo con permisos e invitaciones, clientes, casos, actuaciones, pendientes, facturación, inicio. En https://www.tegialegal.com/panel/
- ✅ Fase 2 (09/12): portal de clientes en https://www.tegialegal.com/portal/
- ✅ Fase 3 (09/12): prospección (importar base, tandas con aprobación, calendario, calentamiento, seguimiento, suscripción con evidencia, historial por correo). Envío apagado hasta que el usuario apruebe.
- ✅ Fase 4 (10/12): CRM (renombra Prospección) con flujos de correo, analíticas de campañas y formularios, panel rediseñado con logo e íconos de ayuda, envío automático con página de un solo uso para la clave. 460 pruebas; desplegado y verificado el 10/12. Falta que el usuario guarde la clave de info@tegia-legal.com.
- ✅ Ajustes (15/12): guía práctica según Word nuevo, firmas nuevas (María Camila y Alexandra), pie de correo sin recuadro, LinkedIn de la empresa y de María Camila en el sitio.
- ⏳ IA para redactar en el panel (CRM): espera la cuenta de la API de Claude del usuario.
- ✅ WordPress retirado (15/12): archivos y base borrados, copia en respaldo-wordpress-20261130/.
- ✅ Bandeja de Aprobaciones, API de agentes y 3 tareas programadas (revisor diario, contenido semanal, pedidos a la IA) — 15/12. Pendiente del usuario: crear la llave del agente en el panel y guardarla con el formulario seguro.
- ✅ CRM: programar envíos semanales por flujo y seguimiento de interesados — 15/12.
- ✅ CRM 2.0 (21/12): flujo con ID único (FL-002), cada email #n con texto, fechas y botón de aprobar, calendario por grupo, «Programar toda la base», Envíos por fecha y Analíticas por flujo. Migración 010 aplicada. Falta que el usuario apruebe los emails del FL-002 en el panel.
- ⏳ Conectar Meta (Instagram/Facebook) y agente de mensajes, cuando el usuario dé acceso.

## Agentes y "turnos" (tareas programadas)
Las sesiones de Claude no están siempre encendidas; los "agentes" son tareas programadas que arrancan una sesión, hacen su trabajo y dejan resultados. Pocas tareas, bien definidas.
- Diario (mañana): resumen de nuevos contactos/formularios y estado del warm-up.
- Diario (tarde): revisión de entregabilidad (rebotes, quejas) con alertas.
- Semanal: informe de campañas con insights y propuestas de mejora.
- Semanal: borradores de la próxima campaña en español para aprobación humana.
- Regla: ningún agente envía campañas sin aprobación humana explícita.

## Tablero del proyecto
Artefacto "Tablero Tegia Legal" en claude.ai con el estado de este plan (enlace en SKILL.md).
