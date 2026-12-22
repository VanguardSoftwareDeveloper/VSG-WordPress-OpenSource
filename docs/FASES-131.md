# Fases del portafolio: 130 proyectos WordPress

**Estado:** 130 carpetas de investigación en este repositorio público; ninguna tiene código fuente ni alcance aprobado.

**N.º 60 retirado (22/12/2026):** el propietario descartó PeruCommerce VSG. Quedan 130 candidatos; la numeración original y los nombres de archivo terminados en `-131` se conservan como identificadores.

| Fase | Entregable | Estado |
| --- | --- | --- |
| F0 — Preparación | Carpeta, README, ficha PLAN-BASE, arquitectura y criterios técnicos comunes | Documentada para los 130 |
| F1 — Alcance | Problema, usuarios, V1, exclusiones, competencia y criterios observables | Pendiente de definición del propietario |
| F2 — Diseño | Contratos REST/datos/roles, flujo UX móvil/escritorio, dependencias, seguridad, integración y costos API | Pendiente |
| F3 — Backend | Implementación PHP/WordPress y persistencia justificada | Pendiente por candidato |
| F4 — UI | Angular + Angular Material, bundles limitados, estados y accesibilidad | Pendiente por candidato |
| F5 — Revisión | Contratos, consumidores, permisos, seguridad, migraciones y riesgos | Pendiente por candidato |
| F6 — Comprobación y distribución | Con autorización: build/tests, licencia, ZIP, fuente y publicación independiente | Pendiente por candidato |

**Regla:** F0 no autoriza ejecutar código, compilar, instalar dependencias, probar, migrar, generar ZIP, publicar ni desplegar. No crear archivos de alcance o API sin las decisiones de F1/F2. Descartar candidatos redundantes si WordPress u otro plugin ya resuelven el problema.

## Secuencia por plugin

1. Leer `AGENTS.md` de raíz, catálogo, estándar técnico, README y PLAN-BASE local.
2. Confirmar usuario destinatario, problema, versión V1 y límites; distinguir función del plugin, servicio externo pagado por usuario y servicio pagado por Vanguard.
3. Aprobar alcance antes de diseñar APIs/tablas/rutas; separar proyecto, versión, datos y licencias.
4. Implementar backend PHP y frontend Angular Material con carga selectiva y sin dependencias genéricas.
5. Revisar estáticamente cambios e interacciones afectadas; comprobar mediante pruebas/compilaciones únicamente con autorización.
6. Entregar ZIP por plugin, fuentes correspondientes y avisos de licencia cuando proceda, sin publicar el monorepositorio ni información privada.

## Extensiones transversales a decidir por producto

- **F1:** evaluar nombre de trabajo, riesgo de colisión, mercado/idiomas reales y utilidad concreta de integrar asistentes. Los nombres están en [identidades](IDENTIDADES-131.md).
- **F2:** definir i18n y traducciones según [política de idiomas](INTERNACIONALIZACION-131.md); si MCP aporta valor real, definir herramientas, permisos y modalidad de conexión con [estrategia MCP](MCP-CLAUDE-CODEX-131.md).
- **F3/F4:** implementar solo lo aprobado y mantener funcionamiento completo sin IA.
- **F5/F6:** revisar seguridad e internacionalización, y documentar integraciones MCP ejecutadas solo cuando existan y hayan sido probadas.
- **OSS:** conservar evidencia pública real de licencia, código, releases y contribuciones, según [registro de impacto](OPEN-SOURCE-IMPACT.md). Nunca fabricar señales para una selección.
