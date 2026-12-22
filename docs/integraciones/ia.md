# IA y ayudantes

## Conexión

| Variable | Valor |
|---|---|
| `AI_PROVIDER` | `anthropic`, u `openai` para OpenAI y servicios con su misma API |
| `AI_MODEL` | Nombre exacto del modelo del proveedor |
| `AI_API_KEY` | Clave de la API |
| `AI_BASE_URL` | Solo si el servicio no es el oficial |
| `AI_TIMEOUT_SECONDS`, `AI_MAX_TOKENS` | Opcionales: 25 y 1500 |

Sin proveedor, clave o modelo:
- en producción la IA **no aparece**;
- en desarrollo y pruebas responde el proveedor simulado, y la pantalla lo avisa.

Después de conectar, la consola habilita cada función en el plan y el administrador de la organización la enciende y elige los roles. Todo empieza apagado (ADR 0054).

Antes de usar datos reales, el contrato con el proveedor debe excluir el entrenamiento con ellos y fijar una retención mínima (ADR 0028). Eso lo gestiona el dueño; el código no lo puede comprobar.

## Ayudantes

| Ayudante | Dónde | Qué hace | Qué no hace |
|---|---|---|---|
| Del empleado | WhatsApp, texto libre | Abre una opción del menú o responde con la ayuda publicada, citando el artículo | No envía solicitudes, marca ni aprueba. Las verificaciones por código siguen igual |
| De planilla | Nómina → Revisión, «Explicar los hallazgos con IA» | Agrupa los hallazgos que ya detectó el cálculo y dice qué revisar primero | No calcula, no marca como revisado, no cierra |
| De consultas | Asistente de IA → Consultar | Responde con una cifra: dotación, ingresos, salidas, rotación, contratos por vencer y aprobaciones pendientes | No muestra lo que el usuario no puede ver |
| De redacción | Asistente de IA → Borradores | Puestos, comunicados, preguntas y devoluciones | No publica: una persona lo acepta |
| De resúmenes | Asistente de IA → Resúmenes | CV y comentarios de encuestas | No puntúa ni ordena candidatos |

Activación: el del empleado usa el caso `help_assistant`; el de planilla, `summaries`.

## Qué se envía al proveedor

- Los correos, y los números de ocho dígitos o más (documentos, celulares, cuentas), se reemplazan antes de enviar.
- El de planilla no envía nombres, códigos ni montos: solo la regla, el porcentaje y los conceptos. El nombre se agrega después, en el servidor.
- Los nombres propios que la persona escriba en su pregunta, o que estén en un CV, **sí viajan**.
- En WhatsApp, lo que mencione salud, denuncias, sanciones o despidos pasa a RRHH sin llegar a la IA. Funciona por palabras: no detecta todas las formas de decirlo.

## Reglas para agregar un ayudante

1. Solo herramientas de lectura en `AiToolRegistry`; una prueba falla si se agrega una acción.
2. Los datos se leen con el permiso y el alcance de quien pregunta.
3. Cada uso queda en la bitácora de IA.
4. Nada que decida sobre contratar, cesar, sancionar, promover o cambiar sueldos. El reglamento de la Ley 31814 (DS 115-2025-PCM) trata como de alto riesgo la IA usada para seleccionar, evaluar o cesar personas y pide supervisión humana.
