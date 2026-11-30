W = "https://www.tegialegal.com/"
CIERRE = "Escríbenos por este chat y te respondemos en horario hábil (lunes a viernes, 9:00 a. m. – 6:00 p. m.)."

ITEMS = [
 dict(code="TL-00", col="Empieza aquí", tag="Sin costo", name="Diagnóstico jurídico gratuito",
  sub="Tu primera evaluación legal, sin costo",
  bullets=["Confidencial", "Respuesta de un abogado en menos de 24 horas hábiles", "Te decimos por dónde empezar"],
  desc="Cuéntanos qué necesita tu empresa y un abogado de Tegia Legal te da una primera evaluación, sin costo y confidencial, con respuesta en menos de 24 horas hábiles. Te decimos qué priorizar y cuál es la mejor forma de trabajar contigo.\n\nPor tu seguridad, no envíes por este medio datos de salud, información de menores ni documentos de identidad.",
  link=W+"#diagnostico", photo="foto-12.jpg"),

 dict(code="TL-01", col="Formas de trabajar", tag="Recomendado", name="Abogado de cabecera",
  sub="Tu equipo legal externo, por tarifa fija mensual",
  bullets=["Conoce tu empresa a fondo", "Revisión de contratos", "Alertas normativas"],
  desc="Un equipo legal externo que conoce tu empresa. Consultas, revisión de contratos y alertas normativas por una tarifa fija mensual, sin sorpresas.\n\nSe contrata a través de nuestros planes Esencial, Crecimiento o Estratégico.",
  link=W+"#planes", split="abogada-cabecera.png"),

 dict(code="TL-02", col="Planes mensuales", tag="Plan mensual", name="Plan Esencial",
  sub="Normalización y formalización empresarial",
  bullets=["Revisamos tus obligaciones legales", "Ordenamos lo que está pendiente", "Llevamos tu empresa a un cumplimiento óptimo"],
  desc="Ponemos tu empresa en regla. Revisamos y ordenamos sus obligaciones legales para llevarla a un estado óptimo de cumplimiento.\n\nTarifa fija mensual. Escríbenos para cotizar tu plan.",
  link=W+"#planes", band="tarjetas.png"),

 dict(code="TL-03", col="Planes mensuales", tag="Más elegido", name="Plan Crecimiento",
  sub="Crecimiento y consolidación",
  bullets=["Para empresas que ya están en regla", "Respaldo legal en cada decisión", "Acompañamiento continuo"],
  desc="Para empresas que ya están en regla y quieren crecer con respaldo legal en cada decisión.\n\nTarifa fija mensual. Escríbenos para cotizar tu plan.",
  link=W+"#planes", band="tarjetas.png"),

 dict(code="TL-04", col="Planes mensuales", tag="Plan mensual", name="Plan Estratégico",
  sub="Medianas empresas y grupos empresariales",
  bullets=["Tu área legal externa", "Al lado de la gerencia", "Decisiones de alto impacto"],
  desc="Para medianas empresas y grupos empresariales. Somos tu área legal externa, al lado de la gerencia en las decisiones de alto impacto.\n\nTarifa fija mensual. Escríbenos para cotizar tu plan.",
  link=W+"#planes", band="tarjetas.png"),

 dict(code="TL-05", col="Formas de trabajar", tag="Precio cerrado", name="Proyectos puntuales",
  sub="Alcance, tiempo y precio cerrado",
  bullets=["Constitución de sociedades", "Registro de marca", "Actualización de reglamentos"],
  desc="¿Necesitas algo concreto? Constituir una sociedad, registrar tu marca o actualizar tu reglamento, con alcance, tiempo y precio cerrado desde el inicio.\n\nEscríbenos y cotizamos tu proyecto.",
  link=W+"#servicios"),

 dict(code="TL-06", col="Formas de trabajar", tag="Por escrito", name="Consultoría y conceptos jurídicos",
  sub="Respuestas claras y accionables",
  bullets=["Conceptos jurídicos", "Diagnósticos legales", "Due diligence"],
  desc="Respuestas por escrito, claras y accionables, para decidir con seguridad: conceptos jurídicos, diagnósticos legales y due diligence.\n\nEscríbenos para agendar tu consulta.",
  link=W+"#servicios", split="reunion-consultoria.png", pos="30% 70%"),

 dict(code="TL-07", col="Formas de trabajar", tag="Recupera tu dinero", name="Cobro de cartera",
  sub="Recuperamos lo que te deben",
  bullets=["Gestión prejurídica", "Acuerdos de pago", "Proceso ejecutivo con medidas cautelares"],
  desc="Recuperamos lo que te deben: gestión prejurídica, acuerdos de pago y, si hace falta, proceso ejecutivo con medidas cautelares.\n\nEscríbenos con el detalle de las facturas o títulos pendientes.",
  link=W+"#servicios"),

 dict(code="TL-08", col="Áreas de práctica", tag="Área de práctica", name="Laboral y seguridad social",
  sub="Equipos sólidos, cero sorpresas laborales",
  bullets=["Contratos y pactos de confidencialidad", "Procesos disciplinarios y terminaciones", "Requerimientos del MinTrabajo y la UGPP"],
  desc="Contrata, gestiona y desvincula con seguridad jurídica, y cumple la Reforma Laboral (Ley 2466 de 2025).\n\n• Reglamento Interno y Manual de Convivencia\n• Contratos y pactos de confidencialidad\n• Procesos disciplinarios y terminaciones\n• Requerimientos del Ministerio del Trabajo y la UGPP",
  link=W+"#areas"),

 dict(code="TL-09", col="Áreas de práctica", tag="Reforma Laboral", name="Actualización de Reglamento Interno y Manual de Convivencia",
  short="Reglamento Interno y Manual de Convivencia",
  sub="Ajústalos a la Ley 2466 de 2025",
  bullets=["Reglamento Interno de Trabajo", "Manual de Convivencia", "Ajustados a la Reforma Laboral"],
  desc="Actualizamos el Reglamento Interno de Trabajo y el Manual de Convivencia de tu empresa para que cumplan la Reforma Laboral (Ley 2466 de 2025).\n\nProyecto con alcance, tiempo y precio cerrado. Escríbenos para cotizar.",
  link=W+"#areas"),

 dict(code="TL-10", col="Áreas de práctica", tag="Área de práctica", name="Corporativo",
  sub="Una empresa bien estructurada desde adentro",
  bullets=["Constitución de SAS y holdings familiares", "Reformas de estatutos y aumentos de capital", "Asambleas, actas y dividendos"],
  desc="Creamos, organizamos y hacemos crecer tu sociedad con reglas claras entre socios.\n\n• Constitución de SAS y holdings familiares\n• Reformas de estatutos y aumentos de capital\n• Asambleas, actas y dividendos\n• Acuerdos de accionistas y gobierno corporativo",
  link=W+"#areas"),

 dict(code="TL-11", col="Áreas de práctica", tag="Área de práctica", name="Comercial y contratos",
  sub="Contratos que protegen tu negocio",
  bullets=["Suministro, distribución y marca propia", "Arrendamientos comerciales y de bodegas", "Transporte, servicios y alianzas"],
  desc="Redactamos, revisamos y negociamos los acuerdos con clientes, proveedores y aliados.\n\n• Suministro, distribución y marca propia\n• Arrendamientos comerciales y de bodegas\n• Transporte, servicios y alianzas\n• Cobro de cartera y procesos ejecutivos",
  link=W+"#areas"),

 dict(code="TL-12", col="Áreas de práctica", tag="Área de práctica", name="Propiedad intelectual",
  sub="Tu marca y tus creaciones, protegidas",
  bullets=["Registro de marcas y vigilancia marcaria", "Oposiciones y respuestas", "Licencias, cesiones y derechos de autor"],
  desc="Registramos y defendemos los activos intangibles que hacen única a tu empresa.\n\n• Registro de marcas y vigilancia marcaria\n• Oposiciones y respuestas a oposiciones\n• Licencias y cesiones de marca\n• Derechos de autor y contenidos",
  link=W+"#areas"),

 dict(code="TL-13", col="Áreas de práctica", tag="Área de práctica", name="Tecnología, datos y criptoactivos",
  sub="Innovación con respaldo legal",
  bullets=["Protección de datos personales (Ley 1581)", "Términos, privacidad, SaaS y uso de IA", "Criptoactivos, SAGRILAFT y smart contracts"],
  desc="Acompañamos a empresas digitales y a quienes operan con criptoactivos para que crezcan cumpliendo la regulación.\n\nTecnología y datos:\n• Protección de datos personales (Ley 1581)\n• Términos, privacidad y e-commerce\n• Contratos de software y licencias SaaS\n• Políticas internas de uso de IA\n\nCriptoactivos y Web3:\n• Estructuración legal de proyectos con activos virtuales\n• Análisis regulatorio, tributario y de reporte\n• SAGRILAFT y debida diligencia\n• Tokenización y revisión de smart contracts",
  link=W+"#areas", tech=True),
]
