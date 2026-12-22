<?php

/**
 * Textos por defecto de los avisos (NOT-1). Cada organización puede reemplazarlos en
 * Configuración → Mensajes. Las variables van entre llaves: {name}.
 */
return [
    'email' => [
        'open' => 'Abrir',
        'footer' => 'Este es un mensaje automático de tu plataforma de RRHH. Nunca te pediremos tu clave por correo.',
    ],
    'templates' => [
        'compliance.notice_assigned' => [
            'in_app' => ['subject' => 'Requerimiento de la autoridad asignado', 'body' => 'Te asignaron la notificación {reference} de {company}; vence el {due_on}.'],
            'email' => ['subject' => 'Tienes un requerimiento de la autoridad', 'body' => "Hola {name}:\n\nTe asignaron la notificación {reference} de {company} en {organization}. Vence el {due_on}.\n\nRevísala aquí: {link}"],
        ],
        'compliance.notice_due' => [
            'in_app' => ['subject' => 'Requerimiento por vencer', 'body' => 'La notificación {reference} de {company} vence el {due_on}.'],
            'email' => ['subject' => 'Un requerimiento de la autoridad está por vencer', 'body' => "Hola {name}:\n\nLa notificación {reference} de {company} vence el {due_on}.\n\nRevísala aquí: {link}"],
        ],
        'compliance.notice_overdue' => [
            'in_app' => ['subject' => 'Requerimiento vencido', 'body' => 'La notificación {reference} de {company} venció el {due_on} sin respuesta registrada.'],
            'email' => ['subject' => 'Un requerimiento de la autoridad venció', 'body' => "Hola {name}:\n\nLa notificación {reference} de {company} venció el {due_on} sin respuesta registrada.\n\nRevísala aquí: {link}"],
        ],
        'compliance.mailbox_unchecked' => [
            'in_app' => ['subject' => 'Casilla electrónica sin revisar', 'body' => 'No se registró la revisión de la casilla de {company} en los últimos {days} días hábiles.'],
            'email' => ['subject' => 'Falta registrar la revisión de la casilla electrónica', 'body' => "Hola {name}:\n\nNo se registró la revisión diaria de la casilla electrónica de {company} en los últimos {days} días hábiles.\n\nRegístrala aquí: {link}"],
        ],
        'unions.leave_exceeded' => [
            'in_app' => ['subject' => 'Licencia sindical sobre el cupo', 'body' => '{employee} usó {used} días de licencia sindical en {year}; el cupo es {granted}. Requiere autorización.'],
            'email' => ['subject' => 'Licencia sindical sobre el cupo', 'body' => "Hola {name}:\n\nUn dirigente superó su cupo de licencia sindical de {year}. Revisa y autoriza el exceso.\n\nMíralo aquí: {link}"],
        ],
        'unions.agreement_expiring' => [
            'in_app' => ['subject' => 'Convenio colectivo por vencer', 'body' => 'El convenio «{agreement}» con {union} vence el {valid_to}. Registra la decisión de continuidad.'],
            'email' => ['subject' => 'Un convenio colectivo está por vencer', 'body' => "Hola {name}:\n\nEl convenio «{agreement}» con {union} vence el {valid_to}. Registra la decisión de continuidad.\n\nMíralo aquí: {link}"],
        ],
        'privacy.request_due' => [
            'in_app' => ['subject' => 'Solicitud de datos personales por vencer', 'body' => 'Una solicitud de {kind} vence el {due_on} ({days} días hábiles).'],
            'email' => ['subject' => 'Una solicitud de datos personales está por vencer', 'body' => "Hola {name}:\n\nUna solicitud de {kind} vence el {due_on}. Atiéndela antes del plazo.\n\nMírala aquí: {link}"],
        ],
        'privacy.incident_due' => [
            'in_app' => ['subject' => 'Incidente de datos por notificar', 'body' => 'El incidente «{incident}» debe notificarse a la autoridad antes de {due_at}.'],
            'email' => ['subject' => 'Un incidente de datos debe notificarse', 'body' => "Hola {name}:\n\nEl incidente «{incident}» debe notificarse a la autoridad antes de {due_at}.\n\nMíralo aquí: {link}"],
        ],
        'approval.pending' => [
            'in_app' => ['subject' => 'Solicitud por aprobar', 'body' => '{requester} envió una solicitud de {type} (nivel {level}).'],
            'email' => ['subject' => 'Tienes una solicitud por aprobar', 'body' => "Hola {name}:\n\nTienes una solicitud de {type} esperando tu decisión en {organization}.\n\nRevísala aquí: {link}\n\nPor seguridad, el detalle solo se ve al ingresar."],
        ],
        'approval.reminder' => [
            'in_app' => ['subject' => 'Recordatorio: solicitud por aprobar', 'body' => 'La solicitud de {type} de {requester} sigue esperando tu decisión.'],
            'email' => ['subject' => 'Recordatorio: tienes una solicitud por aprobar', 'body' => "Hola {name}:\n\nUna solicitud de {type} sigue esperando tu decisión en {organization}.\n\nRevísala aquí: {link}"],
        ],
        'approval.escalated' => [
            'in_app' => ['subject' => 'Solicitud escalada a ti', 'body' => 'La solicitud de {type} de {requester} venció su plazo y ahora te toca decidir.'],
            'email' => ['subject' => 'Una solicitud vencida pasó a tu cargo', 'body' => "Hola {name}:\n\nUna solicitud de {type} venció su plazo y ahora espera tu decisión en {organization}.\n\nRevísala aquí: {link}"],
        ],
        'approval.approved' => [
            'in_app' => ['subject' => 'Tu solicitud fue aprobada', 'body' => 'Tu solicitud de {type} fue aprobada.'],
            'email' => ['subject' => 'Tu solicitud fue aprobada', 'body' => "Hola {name}:\n\nTu solicitud de {type} fue aprobada.\n\nMira el detalle aquí: {link}"],
        ],
        'approval.rejected' => [
            'in_app' => ['subject' => 'Tu solicitud fue rechazada', 'body' => 'Tu solicitud de {type} fue rechazada: «{reason}».'],
            'email' => ['subject' => 'Tu solicitud fue rechazada', 'body' => "Hola {name}:\n\nTu solicitud de {type} fue rechazada. El motivo está en la aplicación.\n\nMíralo aquí: {link}"],
        ],
        'task.assigned' => [
            'in_app' => ['subject' => 'Nueva tarea asignada', 'body' => '{title} · vence {due_on}'],
            'email' => ['subject' => 'Tienes una nueva tarea', 'body' => "Hola {name}:\n\nTe asignaron una tarea en {organization}: {title}.\n\nÁbrela aquí: {link}"],
        ],
        'task.overdue' => [
            'in_app' => ['subject' => 'Tarea vencida', 'body' => '{title} venció el {due_on}.'],
            'email' => ['subject' => 'Tienes una tarea vencida', 'body' => "Hola {name}:\n\nLa tarea «{title}» venció el {due_on}.\n\nÁbrela aquí: {link}"],
        ],
        'automation.notice' => [
            'in_app' => ['subject' => '{title}', 'body' => '{message}'],
            'email' => ['subject' => '{title}', 'body' => "Hola {name}:\n\n{message}\n\nMás detalle aquí: {link}"],
        ],
        'automation.failing' => [
            'in_app' => ['subject' => 'Una automatización está fallando', 'body' => 'La regla «{rule}» falló {count} veces seguidas. Último error: {error}'],
            'email' => ['subject' => 'Una automatización está fallando', 'body' => "Hola {name}:\n\nLa regla de automatización «{rule}», de la que eres responsable, falló {count} veces seguidas.\n\nÚltimo error: {error}\n\nRevísala aquí: {link}"],
        ],
        'webhook.failing' => [
            'in_app' => ['subject' => 'Un webhook dejó de entregarse', 'body' => 'La suscripción «{endpoint}» agotó {count} intentos y quedó con error. Revisa el receptor y reanúdala.'],
            'email' => ['subject' => 'Un webhook dejó de entregarse', 'body' => "Hola {name}:\n\nLa suscripción de webhook «{endpoint}» ({url}) agotó {count} intentos de entrega y quedó con error. Ya no recibe eventos nuevos hasta que la reanudes.\n\nRevísala aquí: {link}"],
        ],
        'automation.paused' => [
            'in_app' => ['subject' => 'Una automatización se pausó sola', 'body' => 'La regla «{rule}» se pausó porque se ejecutó demasiadas veces seguidas. Revísala antes de reactivarla.'],
            'email' => ['subject' => 'Una automatización se pausó sola', 'body' => "Hola {name}:\n\nLa regla de automatización «{rule}» se pausó sola porque se ejecutó demasiadas veces en una hora (posible bucle). Revísala antes de reactivarla.\n\nÁbrela aquí: {link}"],
        ],
        'account.security' => [
            'in_app' => ['subject' => 'Aviso de seguridad de tu cuenta', 'body' => '{event}'],
            'email' => ['subject' => 'Aviso de seguridad de tu cuenta', 'body' => "Hola {name}:\n\n{event}\n\nSi no fuiste tú, avisa a RRHH de inmediato."],
        ],
        'organization.suspended' => [
            'in_app' => ['subject' => 'Tu organización fue suspendida', 'body' => 'Tu organización fue suspendida: {reason}. Los datos se conservan; comunícate con soporte para regularizar.'],
            'email' => ['subject' => 'Tu organización fue suspendida', 'body' => "Hola {name}:\n\nLa organización {organization} fue suspendida. Motivo: {reason}.\n\nMientras siga suspendida, sus usuarios no pueden ingresar. Los datos se conservan. Comunícate con soporte de GestiaHR para regularizarla."],
        ],
        'organization.reactivated' => [
            'in_app' => ['subject' => 'Tu organización volvió a estar activa', 'body' => 'La organización está activa otra vez. Todos sus datos siguen disponibles.'],
            'email' => ['subject' => 'Tu organización volvió a estar activa', 'body' => "Hola {name}:\n\nLa organización {organization} está activa otra vez y sus usuarios ya pueden ingresar. Todos los datos siguen disponibles.\n\n{link}"],
        ],
        'organization.activated' => [
            'in_app' => ['subject' => 'Tu organización ya está activa', 'body' => 'La prueba terminó y la organización quedó activa.'],
            'email' => ['subject' => 'Tu organización ya está activa', 'body' => "Hola {name}:\n\nLa organización {organization} pasó de prueba a activa. Todo lo que registraron durante la prueba se conserva.\n\n{link}"],
        ],
        'organization.cancelled' => [
            'in_app' => ['subject' => 'Tu organización fue dada de baja', 'body' => 'La organización fue dada de baja: {reason}. Los datos se conservan hasta el {retention_until}.'],
            'email' => ['subject' => 'Tu organización fue dada de baja', 'body' => "Hola {name}:\n\nLa organización {organization} fue dada de baja. Motivo: {reason}.\n\nSus datos se conservan hasta el {retention_until}. Hasta esa fecha puedes pedir a soporte una exportación completa o la reactivación."],
        ],
        'notifications.email_bounced' => [
            'in_app' => ['subject' => 'Un correo rebotó', 'body' => 'El correo de {user} rebotó y ya no se usa. Corrígelo en su cuenta o reactívalo desde el registro de entregas.'],
            'email' => ['subject' => 'Un correo de tu organización rebotó', 'body' => "Hola {name}:\n\nEl correo de {user} rebotó en {organization} y dejó de usarse; sus avisos le llegan en la aplicación o por mensaje al celular.\n\nCorrígelo aquí: {link}"],
        ],
        'people.dependent_majority' => [
            'in_app' => ['subject' => 'Un hijo derechohabiente cumplió la mayoría de edad', 'body' => 'Revisa si el hijo de {employee} sigue como derechohabiente (estudios, incapacidad) o dalo de baja.'],
            'email' => ['subject' => 'Revisa un derechohabiente', 'body' => "Hola {name}:\n\nUn hijo derechohabiente de {employee} cumplió la mayoría de edad en {organization}. Revisa si sigue como derechohabiente o dalo de baja.\n\nRevísalo aquí: {link}"],
        ],
        'people.bank_account_requested' => [
            'in_app' => ['subject' => 'Se registró una cuenta de pago a tu nombre', 'body' => 'Se registró la cuenta terminada en {last4} para tus pagos. Si no lo pediste, avisa a RRHH de inmediato.'],
            'email' => ['subject' => 'Se registró una cuenta de pago a tu nombre', 'body' => "Hola {name}:\n\nEn {organization} se registró la cuenta terminada en {last4} para tus pagos; queda pendiente de aprobación.\n\nSi no lo pediste, avisa a RRHH de inmediato."],
        ],
        'people.bank_account_changed' => [
            'in_app' => ['subject' => 'Tu cuenta de pago cambió', 'body' => 'Tus pagos se abonarán en la cuenta terminada en {last4}. Si no lo pediste, avisa a RRHH de inmediato.'],
            'email' => ['subject' => 'Tu cuenta de pago cambió', 'body' => "Hola {name}:\n\nEn {organization}, tus pagos se abonarán desde ahora en la cuenta terminada en {last4}.\n\nSi no lo pediste, avisa a RRHH de inmediato."],
        ],
        'absences.subsidy_started' => [
            'in_app' => ['subject' => '{employee} tiene {days} días de subsidio por tramitar', 'body' => 'El descanso de {employee} pasa a subsidio desde el {starts_on} ({days} días). Presenta la solicitud de reembolso y registra su seguimiento.'],
            'email' => ['subject' => '{employee} tiene {days} días de subsidio por tramitar', 'body' => "Hola {name}:\n\nEn {organization}, el descanso de {employee} pasa a subsidio desde el {starts_on} ({days} días). Presenta la solicitud de reembolso y registra su seguimiento aquí: {link}"],
        ],
        'exports.ready' => [
            'in_app' => ['subject' => 'Tu exportación de {resource} está lista', 'body' => 'El archivo de {resource} ({rows} filas) ya se puede descargar.'],
            'email' => ['subject' => 'Tu exportación de {resource} está lista', 'body' => "Hola {name}:\n\nEn {organization}, el archivo de {resource} ({rows} filas) ya se puede descargar aquí: {link}"],
        ],
        'exports.failed' => [
            'in_app' => ['subject' => 'No se pudo generar la exportación de {resource}', 'body' => 'La exportación de {resource} no se completó. Vuelve a pedirla; si se repite, avisa a soporte.'],
            'email' => ['subject' => 'No se pudo generar la exportación de {resource}', 'body' => "Hola {name}:\n\nEn {organization}, la exportación de {resource} no se completó. Vuelve a pedirla aquí: {link}"],
        ],
        'reports.run_ready' => [
            'in_app' => ['subject' => 'El reporte {report} está listo', 'body' => 'El reporte {report} ({rows} filas) terminó de ejecutarse.'],
            'email' => ['subject' => 'El reporte {report} está listo', 'body' => "Hola {name}:\n\nEn {organization}, el reporte {report} ({rows} filas) terminó de ejecutarse. Míralo aquí: {link}"],
        ],
        'reports.run_failed' => [
            'in_app' => ['subject' => 'No se pudo ejecutar el reporte {report}', 'body' => 'El reporte {report} no se completó. Vuelve a ejecutarlo; si se repite, avisa a soporte.'],
            'email' => ['subject' => 'No se pudo ejecutar el reporte {report}', 'body' => "Hola {name}:\n\nEn {organization}, el reporte {report} no se completó. Vuelve a ejecutarlo aquí: {link}"],
        ],
        'reports.scheduled_ready' => [
            'in_app' => ['subject' => 'Nuevo envío del reporte {report}', 'body' => '{owner} programó el reporte {report} ({rows} filas), ejecutado con sus permisos. Al abrirlo verás solo lo que tus permisos permiten.'],
            'email' => ['subject' => 'Nuevo envío del reporte {report}', 'body' => "Hola {name}:\n\nEn {organization}, {owner} programó el reporte {report}, ejecutado con sus permisos. Por seguridad no adjuntamos datos: ábrelo aquí y verás solo lo que tus permisos permiten: {link}"],
        ],
        'reports.scheduled_ready_in_app' => [
            'in_app' => ['subject' => 'Nuevo envío del reporte {report}', 'body' => '{owner} programó el reporte {report} ({rows} filas), ejecutado con sus permisos. Al abrirlo verás solo lo que tus permisos permiten.'],
            'email' => ['subject' => 'Nuevo envío del reporte {report}', 'body' => "Hola {name}:\n\nEn {organization}, {owner} programó el reporte {report}. Ábrelo aquí: {link}"],
        ],
        'reports.scheduled_no_access' => [
            'in_app' => ['subject' => 'Hay un envío del reporte {report}', 'body' => '{owner} te incluyó en el envío del reporte {report}, pero no tienes acceso a sus datos. Pide acceso a {owner} o a RRHH.'],
            'email' => ['subject' => 'Hay un envío del reporte {report}', 'body' => "Hola {name}:\n\nEn {organization}, {owner} te incluyó en el envío del reporte {report}, pero no tienes acceso a sus datos. Pide acceso a {owner} o a RRHH."],
        ],
        'reports.delivery_cancelled' => [
            'in_app' => ['subject' => 'Se canceló un envío del reporte {report}', 'body' => 'No se envió el reporte {report} a {recipient} porque ya no tiene acceso (cesó o su usuario está inactivo). Revisa los destinatarios.'],
            'email' => ['subject' => 'Se canceló un envío del reporte {report}', 'body' => "Hola {name}:\n\nEn {organization}, no se envió el reporte {report} a {recipient} porque ya no tiene acceso. Revisa los destinatarios aquí: {link}"],
        ],
        'team.birthday' => [
            'in_app' => ['subject' => 'Cumpleaños de {employee}', 'body' => 'El {date} es el cumpleaños de {employee}, de tu equipo.'],
            'email' => ['subject' => 'Cumpleaños de {employee}', 'body' => "Hola {name}:\n\nEn {organization}, el {date} es el cumpleaños de {employee}, de tu equipo.\n\nMira las fechas de tu equipo aquí: {link}"],
        ],
        'team.anniversary' => [
            'in_app' => ['subject' => '{employee} cumple {years} años en la empresa', 'body' => 'El {date} {employee}, de tu equipo, cumple {years} años desde su ingreso.'],
            'email' => ['subject' => '{employee} cumple {years} años en la empresa', 'body' => "Hola {name}:\n\nEn {organization}, el {date} {employee}, de tu equipo, cumple {years} años desde su ingreso.\n\nMira las fechas de tu equipo aquí: {link}"],
        ],
        'contracts.probation_ending' => [
            'in_app' => ['subject' => 'El periodo de prueba de {employee} termina pronto', 'body' => 'El periodo de prueba de {employee} termina el {ends_on}. Revisa su desempeño antes de esa fecha.'],
            'email' => ['subject' => 'El periodo de prueba de {employee} termina pronto', 'body' => "Hola {name}:\n\nEn {organization}, el periodo de prueba de {employee} termina el {ends_on}. Revisa su desempeño y decide antes de esa fecha.\n\nRevísalo aquí: {link}"],
        ],
        'contracts.expiring' => [
            'in_app' => ['subject' => 'El contrato de {employee} vence en {days_left} días', 'body' => 'El contrato de {employee} vence el {ends_on}. {explanation} Decide si se renueva, se convierte a plazo indeterminado o no se renueva.'],
            'email' => ['subject' => 'El contrato de {employee} vence en {days_left} días', 'body' => "Hola {name}:\n\nEn {organization}, el contrato de {employee} vence el {ends_on} (faltan {days_left} días). {explanation}\n\nDecide si se renueva, se convierte a plazo indeterminado o no se renueva: {link}"],
        ],
        'recruiting.stage_task' => [
            'in_app' => ['subject' => 'Tarea de selección: {candidate}', 'body' => '{candidate} pasó a {stage}. {task}'],
            'email' => ['subject' => 'Tarea de selección: {candidate}', 'body' => "Hola {name}:\n\nEn {organization}, {candidate} pasó a {stage}. {task}\n\nRevísalo aquí: {link}"],
        ],
        'recruiting.internal_application' => [
            'in_app' => ['subject' => '{employee} postuló a una vacante interna', 'body' => '{employee} avanza en el proceso de la vacante «{title}».'],
            'email' => ['subject' => '{employee} postuló a una vacante interna', 'body' => "Hola {name}:\n\nEn {organization}, {employee}, de tu equipo, avanza en el proceso de la vacante interna «{title}».\n\nMás detalles: {link}"],
        ],
        'contracts.cap_approaching' => [
            'in_app' => ['subject' => '{employee} se acerca al tope de contratos a plazo', 'body' => 'Al terminar el contrato que vence el {ends_on}, {employee} queda cerca del tope permitido. {explanation} Renovar podría desnaturalizar el contrato.'],
            'email' => ['subject' => '{employee} se acerca al tope de contratos a plazo', 'body' => "Hola {name}:\n\nEn {organization}, al terminar el contrato que vence el {ends_on}, {employee} queda cerca del tope de contratos a plazo. {explanation}\n\nRenovar podría desnaturalizar el contrato. Revísalo aquí: {link}"],
        ],
        'documents.expiring' => [
            'in_app' => ['subject' => '{document} vence en {days_left} días', 'body' => '{document} ({type}) de {employee} vence el {expires_on}. Pide o sube la versión renovada antes de esa fecha.'],
            'email' => ['subject' => '{document} vence en {days_left} días', 'body' => "Hola {name}:\n\nEn {organization}, {document} ({type}) de {employee} vence el {expires_on} (faltan {days_left} días).\n\nPide o sube la versión renovada antes de esa fecha: {link}"],
        ],
        'documents.expired' => [
            'in_app' => ['subject' => '{document} venció', 'body' => '{document} ({type}) de {employee} venció el {expires_on}. Sube la versión vigente para regularizar el legajo.'],
            'email' => ['subject' => '{document} venció', 'body' => "Hola {name}:\n\nEn {organization}, {document} ({type}) de {employee} venció el {expires_on}.\n\nSube la versión vigente para regularizar el legajo: {link}"],
        ],
        'documents.requested' => [
            'in_app' => ['subject' => 'Te piden un documento: {document}', 'body' => 'Recursos Humanos te pide {document} hasta el {due_on}. {instructions} Entrégalo desde tu portal, en Mis documentos.'],
            'email' => ['subject' => 'Te piden un documento: {document}', 'body' => "Hola {name}:\n\nEn {organization}, Recursos Humanos te pide {document} hasta el {due_on}.\n\n{instructions}\n\nEntrégalo desde tu portal: {link}"],
        ],
        'documents.rejected' => [
            'in_app' => ['subject' => 'Tu documento {document} fue observado', 'body' => 'Recursos Humanos observó {document} ({type}): {reason} Sube una versión corregida.'],
            'email' => ['subject' => 'Tu documento {document} fue observado', 'body' => "Hola {name}:\n\nEn {organization}, Recursos Humanos observó {document} ({type}): {reason}\n\nSube una versión corregida: {link}"],
        ],
        'signatures.requested' => [
            'in_app' => ['subject' => 'Documento por firmar: {document}', 'body' => 'Tienes un documento por firmar: {document}.'],
            'email' => ['subject' => 'Documento por firmar: {document}', 'body' => "Hola {name}:\n\nEn {organization} tienes un documento por firmar: {document}.\n\nRevísalo y fírmalo aquí: {link}"],
        ],
        'signatures.completed' => [
            'in_app' => ['subject' => 'Firma completada: {document}', 'body' => 'Todos firmaron {document}. La constancia de firma quedó en el legajo.'],
            'email' => ['subject' => 'Firma completada: {document}', 'body' => "Hola {name}:\n\nEn {organization}, todos firmaron {document}. La constancia de firma quedó en el legajo.\n\nVer: {link}"],
        ],
        'signatures.declined' => [
            'in_app' => ['subject' => 'Firma rechazada: {document}', 'body' => '{signer} rechazó firmar {document}: {reason}'],
            'email' => ['subject' => 'Firma rechazada: {document}', 'body' => "Hola {name}:\n\nEn {organization}, {signer} rechazó firmar {document}.\nMotivo: {reason}\n\nVer: {link}"],
        ],
        'certificates.requested' => [
            'in_app' => ['subject' => 'Constancia por emitir: {certificate}', 'body' => '{employee} pidió una {certificate}. Revísala y emítela o recházala.'],
            'email' => ['subject' => 'Constancia por emitir: {certificate}', 'body' => "Hola {name}:\n\nEn {organization}, {employee} pidió una {certificate} desde su portal.\n\nEmítela o recházala aquí: {link}"],
        ],
        'certificates.issued' => [
            'in_app' => ['subject' => 'Tu {certificate} está lista', 'body' => 'Tu {certificate} ya está en tus documentos. Puedes descargarla cuando quieras.'],
            'email' => ['subject' => 'Tu {certificate} está lista', 'body' => "Hola {name}:\n\nEn {organization}, tu {certificate} ya fue emitida y quedó en tus documentos.\n\nDescárgala aquí: {link}"],
        ],
        'certificates.rejected' => [
            'in_app' => ['subject' => 'Tu {certificate} no se emitió', 'body' => 'Recursos Humanos no emitió tu {certificate}: {reason}'],
            'email' => ['subject' => 'Tu {certificate} no se emitió', 'body' => "Hola {name}:\n\nEn {organization}, Recursos Humanos no emitió tu {certificate}: {reason}\n\nRevisa tus solicitudes aquí: {link}"],
        ],
        'objectives.approval_requested' => [
            'in_app' => ['subject' => 'Objetivo por aprobar: {employee}', 'body' => '{employee} envió el objetivo «{objective}» para tu aprobación.'],
            'email' => ['subject' => 'Objetivo por aprobar: {employee}', 'body' => "Hola {name}:\n\nEn {organization}, {employee} envió el objetivo «{objective}» para tu aprobación.\n\nRevísalo aquí: {link}"],
        ],
        'objectives.at_risk' => [
            'in_app' => ['subject' => 'Objetivo en riesgo: {objective}', 'body' => 'El objetivo «{objective}» de {employee} quedó en riesgo: {reason}'],
            'email' => ['subject' => 'Objetivo en riesgo: {objective}', 'body' => "Hola {name}:\n\nEn {organization}, el objetivo «{objective}» de {employee} quedó en riesgo: {reason}\n\nRevísalo aquí: {link}"],
        ],
        'objectives.stale' => [
            'in_app' => ['subject' => 'Actualiza tu objetivo: {objective}', 'body' => 'Tu objetivo «{objective}» lleva {days} días sin actualizar su avance.'],
            'email' => ['subject' => 'Actualiza tu objetivo: {objective}', 'body' => "Hola {name}:\n\nEn {organization}, tu objetivo «{objective}» lleva {days} días sin actualizar su avance. Registra cómo vas aquí: {link}"],
        ],
        'skills.validation_requested' => [
            'in_app' => ['subject' => 'Habilidad por validar: {employee}', 'body' => '{employee} declaró la habilidad «{skill}» y espera tu validación.'],
            'email' => ['subject' => 'Habilidad por validar: {employee}', 'body' => "Hola {name}:\n\nEn {organization}, {employee} declaró la habilidad «{skill}» y espera tu validación.\n\nRevísala aquí: {link}"],
        ],
        'skills.expiring' => [
            'in_app' => ['subject' => 'Por vencer: {skill}', 'body' => 'La habilidad o certificación «{skill}» de {employee} vence o debe revalidarse el {date}.'],
            'email' => ['subject' => 'Por vencer: {skill}', 'body' => "Hola {name}:\n\nEn {organization}, la habilidad o certificación «{skill}» de {employee} vence o debe revalidarse el {date}.\n\nRevísala aquí: {link}"],
        ],
        'learning.course_assigned' => [
            'in_app' => ['subject' => 'Nuevo curso: {course}', 'body' => 'Te asignaron el curso «{course}». Fecha límite: {due_on}.'],
            'email' => ['subject' => 'Nuevo curso: {course}', 'body' => "Hola {name}:\n\nEn {organization} te asignaron el curso «{course}». Fecha límite: {due_on}.\n\nEmpiézalo aquí: {link}"],
        ],
        'learning.course_due_soon' => [
            'in_app' => ['subject' => 'Curso por vencer: {course}', 'body' => 'El curso «{course}» vence el {due_on}.'],
            'email' => ['subject' => 'Curso por vencer: {course}', 'body' => "Hola {name}:\n\nEn {organization}, el curso «{course}» vence el {due_on}.\n\nContinúalo aquí: {link}"],
        ],
        'learning.course_overdue' => [
            'in_app' => ['subject' => 'Curso vencido: {course}', 'body' => 'El curso «{course}» de {employee} venció el {due_on} sin completarse.'],
            'email' => ['subject' => 'Curso vencido: {course}', 'body' => "Hola {name}:\n\nEn {organization}, el curso «{course}» de {employee} venció el {due_on} sin completarse.\n\nRevísalo aquí: {link}"],
        ],
        'learning.certificate_expiring' => [
            'in_app' => ['subject' => 'Certificado por vencer: {certificate}', 'body' => 'El certificado «{certificate}» de {employee} vence el {date}.'],
            'email' => ['subject' => 'Certificado por vencer: {certificate}', 'body' => "Hola {name}:\n\nEn {organization}, el certificado «{certificate}» de {employee} vence el {date}. Se creó la inscripción para recertificar.\n\nRevísalo aquí: {link}"],
        ],
        'grievances.assigned' => [
            'in_app' => ['subject' => 'Caso asignado: {case}', 'body' => 'Te asignaron el caso {case}. Revísalo en el canal de denuncias.'],
            'email' => ['subject' => 'Caso asignado: {case}', 'body' => "Hola {name}:\n\nEn {organization}: Te asignaron el caso {case}. Revísalo en el canal de denuncias.\n\nRevísalo aquí: {link}"],
        ],
        'grievances.deadline_due' => [
            'in_app' => ['subject' => 'Plazo por vencer: {case}', 'body' => 'El plazo «{deadline}» del caso {case} vence el {due_on}.'],
            'email' => ['subject' => 'Plazo por vencer: {case}', 'body' => "Hola {name}:\n\nEn {organization}: El plazo «{deadline}» del caso {case} vence el {due_on}.\n\nRevísalo aquí: {link}"],
        ],
        'grievances.deadline_overdue' => [
            'in_app' => ['subject' => 'Plazo vencido: {case}', 'body' => 'El plazo «{deadline}» del caso {case} venció el {due_on} sin su acto.'],
            'email' => ['subject' => 'Plazo vencido: {case}', 'body' => "Hola {name}:\n\nEn {organization}: El plazo «{deadline}» del caso {case} venció el {due_on} sin su acto.\n\nRevísalo aquí: {link}"],
        ],
        'grievances.pending_admission' => [
            'in_app' => ['subject' => 'Denuncias por admitir: {count}', 'body' => 'Hay {count} denuncias recibidas esperando admisión.'],
            'email' => ['subject' => 'Denuncias por admitir: {count}', 'body' => "Hola {name}:\n\nEn {organization}: Hay {count} denuncias recibidas esperando admisión.\n\nRevísalo aquí: {link}"],
        ],
        'grievances.reporter_message' => [
            'in_app' => ['subject' => 'Mensaje nuevo en {case}', 'body' => 'El denunciante escribió en el caso {case}.'],
            'email' => ['subject' => 'Mensaje nuevo en {case}', 'body' => "Hola {name}:\n\nEn {organization}: El denunciante escribió en el caso {case}.\n\nRevísalo aquí: {link}"],
        ],
        'discipline.charge_notified' => [
            'in_app' => ['subject' => 'Imputación de cargos {case}', 'body' => 'Se te notificó una imputación. Puedes presentar descargos hasta el {due_on}.'],
            'email' => ['subject' => 'Imputación de cargos {case}', 'body' => "Hola {name}:\n\nEn {organization}: Se te notificó una imputación. Puedes presentar descargos hasta el {due_on}.\n\nRevísalo aquí: {link}"],
        ],
        'discipline.defense_reminder' => [
            'in_app' => ['subject' => 'Descargos por vencer: {case}', 'body' => 'El plazo de descargos del caso {case} vence el {due_on}.'],
            'email' => ['subject' => 'Descargos por vencer: {case}', 'body' => "Hola {name}:\n\nEn {organization}: El plazo de descargos del caso {case} vence el {due_on}.\n\nRevísalo aquí: {link}"],
        ],
        'discipline.defense_received' => [
            'in_app' => ['subject' => 'Descargos recibidos: {case}', 'body' => 'Se recibieron los descargos del caso {case}.'],
            'email' => ['subject' => 'Descargos recibidos: {case}', 'body' => "Hola {name}:\n\nEn {organization}: Se recibieron los descargos del caso {case}.\n\nRevísalo aquí: {link}"],
        ],
        'discipline.measure_notified' => [
            'in_app' => ['subject' => 'Medida comunicada: {case}', 'body' => 'Se comunicó la medida del caso {case}.'],
            'email' => ['subject' => 'Medida comunicada: {case}', 'body' => "Hola {name}:\n\nEn {organization}: Se comunicó la medida del caso {case}.\n\nRevísalo aquí: {link}"],
        ],
        'discipline.reported' => [
            'in_app' => ['subject' => 'Hecho reportado: {case}', 'body' => 'Un jefe reportó un hecho; se abrió el caso {case}.'],
            'email' => ['subject' => 'Hecho reportado: {case}', 'body' => "Hola {name}:\n\nEn {organization}: Un jefe reportó un hecho; se abrió el caso {case}.\n\nRevísalo aquí: {link}"],
        ],
        'surveys.invited' => [
            'in_app' => ['subject' => 'Nueva encuesta: {survey}', 'body' => 'Te invitamos a responder la encuesta «{survey}». Cierra el {closes_on}.'],
            'email' => ['subject' => 'Tu opinión cuenta: {survey}', 'body' => "Hola {name}:\n\nEn {organization} te invitamos a responder la encuesta «{survey}». Cierra el {closes_on}.\n\nRespóndela aquí: {link}"],
        ],
        'surveys.reminder' => [
            'in_app' => ['subject' => 'Recordatorio: {survey}', 'body' => 'La encuesta «{survey}» sigue abierta hasta el {closes_on}.'],
            'email' => ['subject' => 'Recordatorio: {survey}', 'body' => "Hola {name}:\n\nEn {organization}, la encuesta «{survey}» sigue abierta hasta el {closes_on}. Si ya respondiste, ignora este mensaje.\n\nRespóndela aquí: {link}"],
        ],
        'surveys.action_plan_overdue' => [
            'in_app' => ['subject' => 'Plan de acción vencido: {plan}', 'body' => 'El plan de acción «{plan}» venció el {due_on} sin completarse.'],
            'email' => ['subject' => 'Plan de acción vencido: {plan}', 'body' => "Hola {name}:\n\nEn {organization}, el plan de acción «{plan}» venció el {due_on} sin completarse.\n\nRevísalo aquí: {link}"],
        ],
        'attendance.outside_geofence' => [
            'in_app' => ['subject' => 'Marca fuera de la zona: {employee}', 'body' => '{employee} marcó a las {time} fuera de la zona permitida ({distance}).'],
            'email' => ['subject' => 'Marca fuera de la zona: {employee}', 'body' => "Hola {name}:\n\nEn {organization}, {employee} marcó a las {time} fuera de la zona permitida ({distance}). La marca quedó observada.\n\nRevísala aquí: {link}"],
        ],
        'shifts.published' => [
            'in_app' => ['subject' => 'Tu horario del {from} al {to} está publicado', 'body' => 'Ya puedes ver tus turnos del {from} al {to} ({days} días).'],
            'email' => ['subject' => 'Tu horario del {from} al {to} está publicado', 'body' => "Hola {name}:\n\nEn {organization} se publicaron tus turnos del {from} al {to} ({days} días).\n\nRevísalos aquí: {link}"],
        ],
        'shifts.changed' => [
            'in_app' => ['subject' => 'Cambió tu turno del {date}', 'body' => 'Tu turno del {date} ahora es: {shift}. {reason}'],
            'email' => ['subject' => 'Cambió tu turno del {date}', 'body' => "Hola {name}:\n\nEn {organization} cambió tu turno del {date}. Ahora es: {shift}. {reason}\n\nRevisa tu horario aquí: {link}"],
        ],
        'shifts.swap_requested' => [
            'in_app' => ['subject' => '{employee} te propone cambiar el turno del {date}', 'body' => '{employee} quiere intercambiar contigo el turno del {date}. Acéptalo o declínalo desde tu horario.'],
            'email' => ['subject' => '{employee} te propone cambiar el turno del {date}', 'body' => "Hola {name}:\n\nEn {organization}, {employee} te propone intercambiar el turno del {date}.\n\nRespóndele aquí: {link}"],
        ],
        'shifts.swap_decided' => [
            'in_app' => ['subject' => 'Intercambio de turno del {date}: {outcome}', 'body' => 'El intercambio de turno del {date} fue {outcome}.'],
            'email' => ['subject' => 'Intercambio de turno del {date}: {outcome}', 'body' => "Hola {name}:\n\nEn {organization}, el intercambio de turno del {date} fue {outcome}.\n\nRevisa tu horario aquí: {link}"],
        ],
        'vacations.accumulation' => [
            'in_app' => ['subject' => 'Vacaciones acumuladas de {employee}', 'body' => '{explanation}'],
            'email' => ['subject' => 'Vacaciones acumuladas de {employee}', 'body' => "Hola {name}:\n\nEn {organization}, {employee} tiene vacaciones por gozar: {explanation}\n\nRevísalo aquí: {link}"],
        ],
        'integration.paused' => [
            'in_app' => ['subject' => 'La integración «{integration}» se pausó', 'body' => 'La integración «{integration}» falló {failures} veces seguidas y se pausó. Revisa sus errores y reactívala.'],
            'email' => ['subject' => 'La integración «{integration}» se pausó', 'body' => "Hola {name}:\n\nEn {organization}, la integración «{integration}» falló {failures} veces seguidas y se pausó. Los datos no se perdieron: se sincronizan al reactivarla.\n\nRevísala aquí: {link}"],
        ],
        'remote_work.response_due' => [
            'in_app' => ['subject' => 'Responde la solicitud de teletrabajo de {employee}', 'body' => 'El plazo para responder la solicitud de teletrabajo de {employee} vence el {due_on}.'],
            'email' => ['subject' => 'La solicitud de teletrabajo de {employee} vence el {due_on}', 'body' => "Hola {name}:\n\nEn {organization}, el plazo para responder la solicitud de teletrabajo de {employee} vence el {due_on}.\n\nRespóndela aquí: {link}"],
        ],
        'help.article_review_due' => [
            'in_app' => ['subject' => 'Revisa «{title}»', 'body' => 'El artículo «{title}» de la ayuda de tu organización tiene revisión el {review_on}. Quedó marcado por revisar y sigue visible.'],
            'email' => ['subject' => 'Toca revisar «{title}»', 'body' => "Hola {name}:\n\nEn {organization}, el artículo «{title}» de la ayuda tiene revisión el {review_on}. Sigue visible para su audiencia mientras lo revisas.\n\nRevísalo aquí: {link}"],
        ],
        'performance.review_assigned' => [
            'in_app' => ['subject' => 'Evaluación de {evaluee} en «{cycle}»', 'body' => 'Tienes que evaluar a {evaluee} en la campaña «{cycle}». Plazo: {due_on}.'],
            'email' => ['subject' => 'Evaluación de {evaluee} en «{cycle}»', 'body' => "Hola {name}:\n\nEn {organization}, tienes que evaluar a {evaluee} en la campaña «{cycle}». El plazo vence el {due_on}.\n\nEmpieza aquí: {link}"],
        ],
        'performance.review_reminder' => [
            'in_app' => ['subject' => 'Tienes {pending} evaluaciones pendientes', 'body' => 'En la campaña «{cycle}» te faltan {pending} evaluaciones. Plazo: {due_on}.'],
            'email' => ['subject' => 'Tienes {pending} evaluaciones pendientes', 'body' => "Hola {name}:\n\nEn {organization}, en la campaña «{cycle}» te faltan {pending} evaluaciones. El plazo vence el {due_on}.\n\nCompleta tus evaluaciones aquí: {link}"],
        ],
        'announcements.published' => [
            'in_app' => ['subject' => 'Nueva publicación: {title}', 'body' => 'Hay una nueva publicación para ti: «{title}».'],
            'email' => ['subject' => 'Nueva publicación: {title}', 'body' => "Hola {name}:\n\nEn {organization} hay una nueva publicación para ti: «{title}».\n\nLéela aquí: {link}"],
        ],
        'announcements.published_email' => [
            'in_app' => ['subject' => 'Nueva publicación: {title}', 'body' => 'Hay una nueva publicación para ti: «{title}».'],
            'email' => ['subject' => 'Nueva publicación: {title}', 'body' => "Hola {name}:\n\nEn {organization} hay una nueva publicación para ti: «{title}».\n\nLéela aquí: {link}"],
        ],
        'announcements.ack_required' => [
            'in_app' => ['subject' => 'Confirma la lectura: {title}', 'body' => 'Tienes un comunicado que debes leer y confirmar: «{title}».'],
            'email' => ['subject' => 'Confirma la lectura: {title}', 'body' => "Hola {name}:\n\nEn {organization} se publicó un comunicado que debes leer y confirmar: «{title}».\n\nConfírmalo aquí: {link}"],
        ],
        'announcements.ack_reminder' => [
            'in_app' => ['subject' => 'Falta tu confirmación: {title}', 'body' => 'Aún no confirmas la lectura de «{title}».'],
            'email' => ['subject' => 'Falta tu confirmación: {title}', 'body' => "Hola {name}:\n\nEn {organization} aún no confirmas la lectura del comunicado «{title}».\n\nConfírmalo aquí: {link}"],
        ],
        'announcements.ack_escalated' => [
            'in_app' => ['subject' => '{employee} no confirma: {title}', 'body' => '{employee} aún no confirma la lectura de «{title}».'],
            'email' => ['subject' => '{employee} no confirma: {title}', 'body' => "Hola {name}:\n\nEn {organization}, {employee} aún no confirma la lectura del comunicado «{title}» pese al recordatorio.\n\nRevisa el seguimiento aquí: {link}"],
        ],
        'announcements.event_cancelled' => [
            'in_app' => ['subject' => 'Evento cancelado: {title}', 'body' => 'Se canceló el evento «{title}». Motivo: {reason}.'],
            'email' => ['subject' => 'Evento cancelado: {title}', 'body' => "Hola {name}:\n\nEn {organization} se canceló el evento «{title}» en el que estabas inscrito. Motivo: {reason}.\n\nMás información: {link}"],
        ],
        'performance.results_published' => [
            'in_app' => ['subject' => 'Tus resultados de «{cycle}» están publicados', 'body' => 'Ya puedes ver tus resultados de la campaña «{cycle}» y dar tu acuse.'],
            'email' => ['subject' => 'Tus resultados de «{cycle}» están publicados', 'body' => "Hola {name}:\n\nEn {organization}, ya están publicados tus resultados de la campaña «{cycle}». Revísalos y da tu acuse aquí: {link}"],
        ],
        'tickets.created' => [
            'in_app' => ['subject' => 'Nueva solicitud {number}: {subject}', 'body' => '{employee} envió una solicitud de {category}: {subject}.'],
            'email' => ['subject' => 'Nueva solicitud {number}: {subject}', 'body' => "Hola {name}:\n\nEn {organization}, {employee} envió la solicitud {number} ({category}): {subject}.\n\nAtiéndela aquí: {link}"],
        ],
        'tickets.replied' => [
            'in_app' => ['subject' => '{employee} respondió la solicitud {number}', 'body' => '{employee} agregó información a {number}: {subject}.'],
            'email' => ['subject' => '{employee} respondió la solicitud {number}', 'body' => "Hola {name}:\n\nEn {organization}, {employee} respondió la solicitud {number}: {subject}.\n\nRevísala aquí: {link}"],
        ],
        'tickets.updated' => [
            'in_app' => ['subject' => 'Tu solicitud {number} cambió', 'body' => '{number} · {subject}: {status}.'],
            'email' => ['subject' => 'Tu solicitud {number} cambió', 'body' => "Hola {name}:\n\nEn {organization}, tu solicitud {number} ({subject}) ahora está: {status}.\n\nRevisa el detalle aquí: {link}"],
        ],
        'tickets.sla_warning' => [
            'in_app' => ['subject' => 'La solicitud {number} está por vencer', 'body' => '{number} · {subject} vence el {due_at} (cola {queue}).'],
            'email' => ['subject' => 'La solicitud {number} está por vencer', 'body' => "Hola {name}:\n\nEn {organization}, la solicitud {number} ({subject}) de la cola {queue} está por vencer su plazo: {due_at}.\n\nAtiéndela aquí: {link}"],
        ],
        'tickets.sla_breached' => [
            'in_app' => ['subject' => 'La solicitud {number} venció su plazo', 'body' => '{number} · {subject} venció el {due_at} (cola {queue}).'],
            'email' => ['subject' => 'La solicitud {number} venció su plazo', 'body' => "Hola {name}:\n\nEn {organization}, la solicitud {number} ({subject}) de la cola {queue} venció su plazo el {due_at} y se escaló.\n\nRevísala aquí: {link}"],
        ],
        'tickets.auto_closed' => [
            'in_app' => ['subject' => 'Tu solicitud {number} se cerró', 'body' => '{number} · {subject} se cerró por falta de respuesta. Si aún la necesitas, crea una nueva desde la cerrada.'],
            'email' => ['subject' => 'Tu solicitud {number} se cerró', 'body' => "Hola {name}:\n\nEn {organization}, tu solicitud {number} ({subject}) se cerró automáticamente porque pasó el plazo sin respuesta. Si aún la necesitas, crea una nueva enlazada desde su detalle: {link}"],
        ],
        'tickets.satisfaction' => [
            'in_app' => ['subject' => '¿Cómo te atendimos en {number}?', 'body' => 'Valora la atención de tu solicitud {number}: {subject}.'],
            'email' => ['subject' => '¿Cómo te atendimos en {number}?', 'body' => "Hola {name}:\n\nEn {organization}, tu solicitud {number} ({subject}) quedó cerrada. Cuéntanos cómo te atendimos aquí: {link}"],
        ],
        'billing.invoice_issued' => [
            'in_app' => ['subject' => 'Nuevo comprobante de GestiaHR', 'body' => 'Comprobante {number} por {total}, vence el {due_on}.'],
            'email' => ['subject' => 'Tu comprobante de GestiaHR {number}', 'body' => "Hola {name}:\n\nEmitimos el comprobante electrónico {number} de {organization} por {total}, con vencimiento el {due_on}.\n\nRevisa tu estado de cuenta aquí: {link}"],
        ],
        'billing.due_soon' => [
            'in_app' => ['subject' => 'Un comprobante vence pronto', 'body' => 'El comprobante {number} por {total} vence el {due_on}.'],
            'email' => ['subject' => 'Tu comprobante {number} vence el {due_on}', 'body' => "Hola {name}:\n\nEl comprobante {number} de {organization} por {total} vence el {due_on}. Si ya pagaste, no hace falta hacer nada.\n\nRevisa tu estado de cuenta aquí: {link}"],
        ],
        'billing.overdue' => [
            'in_app' => ['subject' => 'Tienes un comprobante vencido', 'body' => 'El comprobante {number} por {total} venció el {due_on}. Si sigue sin pagarse, la organización se suspende el {suspend_on}.'],
            'email' => ['subject' => 'Comprobante vencido: {number}', 'body' => "Hola {name}:\n\nEl comprobante {number} de {organization} por {total} venció el {due_on}. Si sigue sin pagarse, la organización se suspende el {suspend_on}: nadie podrá operar hasta regularizar, y los datos se conservan.\n\nRevisa tu estado de cuenta aquí: {link}"],
        ],
        'payslips.published' => [
            'in_app' => ['subject' => 'Tu boleta de {period} está disponible', 'body' => 'Ya puedes ver y descargar tu boleta de pago de {period} en tu portal.'],
            'email' => ['subject' => 'Tu boleta de {period} está disponible', 'body' => "Hola {name}:\n\nEn {organization}, tu boleta de pago de {period} ya está en tu portal.\n\nRevísala aquí: {link}"],
        ],
        'payslips.acknowledgement_pending' => [
            'in_app' => ['subject' => 'Confirma la recepción de tu boleta de {period}', 'body' => 'Tu empresa pide que confirmes que recibiste tu boleta de {period}.'],
            'email' => ['subject' => 'Confirma la recepción de tu boleta de {period}', 'body' => "Hola {name}:\n\nEn {organization}, falta que confirmes la recepción de tu boleta de {period}.\n\nConfírmala aquí: {link}"],
        ],
        'payroll.obligation_due' => [
            'in_app' => ['subject' => 'Vence {obligation} de {company}', 'body' => '{obligation} de {company} vence el {due_on}.'],
            'email' => ['subject' => 'Vence {obligation} de {company}', 'body' => "Hola {name}:\n\nEn {organization}, {obligation} de {company} vence el {due_on}. Revisa el tablero de obligaciones: {link}"],
        ],
        'payroll.obligation_overdue' => [
            'in_app' => ['subject' => '{obligation} de {company} está vencida', 'body' => '{obligation} de {company} venció el {due_on} y no figura como cumplida.'],
            'email' => ['subject' => '{obligation} de {company} está vencida', 'body' => "Hola {name}:\n\nEn {organization}, {obligation} de {company} venció el {due_on} y no figura como cumplida. Revísala aquí: {link}"],
        ],
        'payroll.legal_update' => [
            'in_app' => ['subject' => 'Novedad normativa: {title}', 'body' => 'Vigente desde el {valid_from} ({legal_source}). Revisa el detalle en Parámetros legales.'],
            'email' => ['subject' => 'Novedad normativa: {title}', 'body' => "Hola {name}:\n\nSe publicó una actualización de parámetros legales que aplica a {organization}: {title}, vigente desde el {valid_from} ({legal_source}).\n\nRevisa el detalle aquí: {link}"],
        ],
        'payroll.legal_update_open_period' => [
            'in_app' => ['subject' => 'Novedad normativa en un periodo abierto', 'body' => '{title}, vigente desde el {valid_from}, toca {open_periods} periodo(s) de planilla abierto(s). Simula antes de cerrar.'],
            'email' => ['subject' => 'Novedad normativa en un periodo abierto: {title}', 'body' => "Hola {name}:\n\nSe publicó {title} ({legal_source}), vigente desde el {valid_from}. Toca {open_periods} periodo(s) de planilla abierto(s) de {organization}: simula la diferencia antes de cerrar. Los periodos cerrados no se recalculan.\n\nRevisa el detalle aquí: {link}"],
        ],
        'limits.warning' => [
            'in_app' => ['subject' => 'Te acercas al límite del plan', 'body' => '{metric}: {current} de {limit} ({percent} %). Revisa el consumo antes de llegar al tope.'],
            'email' => ['subject' => 'Tu organización se acerca a un límite del plan', 'body' => "Hola {name}:\n\nEn {organization}, {metric} va en {current} de {limit} ({percent} %). Al llegar al tope no se podrán hacer nuevas altas o subidas; lo que ya existe sigue funcionando.\n\nRevisa el consumo y cómo ampliarlo aquí: {link}"],
        ],
        'sst.incident_reported' => [
            'in_app' => ['subject' => 'Nuevo reporte de SST {number}', 'body' => 'Se reportó {kind} ({number}). Revísalo y clasifícalo.'],
            'email' => ['subject' => 'Nuevo reporte de SST {number}', 'body' => "Hola {name}:\n\nSe reportó {kind} con el número {number} en {organization}. Revísalo y clasifícalo aquí: {link}"],
        ],
        'sst.investigation_assigned' => [
            'in_app' => ['subject' => 'Te asignaron la investigación {number}', 'body' => 'Eres responsable de investigar el incidente {number}.'],
            'email' => ['subject' => 'Te asignaron la investigación {number}', 'body' => "Hola {name}:\n\nTe asignaron la investigación del incidente {number} en {organization}. Míralo aquí: {link}"],
        ],
        'sst.corrective_action_overdue' => [
            'in_app' => ['subject' => 'Medida correctiva vencida', 'body' => 'La medida «{description}» venció el {due_on} sin ejecutarse.'],
            'email' => ['subject' => 'Medida correctiva vencida', 'body' => "Hola {name}:\n\nLa medida correctiva «{description}» venció el {due_on} sin ejecutarse. Revísala aquí: {link}"],
        ],
        'sst.corrective_action_escalated' => [
            'in_app' => ['subject' => 'Medida correctiva escalada', 'body' => 'La medida «{description}» lleva {days} días vencida (venció el {due_on}).'],
            'email' => ['subject' => 'Medida correctiva escalada', 'body' => "Hola {name}:\n\nLa medida correctiva «{description}» lleva {days} días vencida desde el {due_on} y se escaló. Revísala aquí: {link}"],
        ],
        'sst.exam_expiring' => [
            'in_app' => ['subject' => 'Examen médico ocupacional por vencer', 'body' => 'El examen de {employee} vence el {due_on}.'],
            'email' => ['subject' => 'Examen médico ocupacional por vencer', 'body' => "Hola {name}:\n\nEl examen médico ocupacional de {employee} vence el {due_on}. Prográmalo aquí: {link}"],
        ],
        'sst.meeting_called' => [
            'in_app' => ['subject' => 'Convocatoria a sesión del comité de SST', 'body' => 'Sesión {kind} del comité el {date}.'],
            'email' => ['subject' => 'Convocatoria a sesión del comité de SST', 'body' => "Hola {name}:\n\nSe convocó a la sesión {kind} del comité de SST para el {date}. Mira la agenda aquí: {link}"],
        ],
        'sst.vacancy_proposed' => [
            'in_app' => ['subject' => 'Vacancia propuesta en el comité de SST', 'body' => '{employee}: {reason}'],
            'email' => ['subject' => 'Vacancia propuesta en el comité de SST', 'body' => "Hola {name}:\n\nSe propone la vacancia de {employee} en el comité de SST: {reason}. Revísala aquí: {link}"],
        ],
        'limits.reached' => [
            'in_app' => ['subject' => 'Llegaste al límite del plan', 'body' => '{metric}: {current} de {limit}. Las nuevas altas o subidas quedan bloqueadas hasta ampliar el plan o liberar espacio.'],
            'email' => ['subject' => 'Tu organización llegó a un límite del plan', 'body' => "Hola {name}:\n\nEn {organization}, {metric} llegó a {current} de {limit}. Desde ahora no se pueden hacer nuevas altas o subidas de ese tipo; todo lo registrado sigue disponible.\n\nAmplía el plan o suma un complemento aquí: {link}"],
        ],
        'onboarding.task_overdue' => [
            'in_app' => ['subject' => 'Tarea de onboarding vencida: {title}', 'body' => 'La tarea «{title}» del ingreso de {employee} venció hace {days} días.'],
            'email' => ['subject' => 'Tarea de onboarding vencida: {title}', 'body' => "Hola {name}:\n\nEn {organization}, la tarea «{title}» del ingreso de {employee} venció hace {days} días. Complétala aquí: {link}"],
        ],
        'onboarding.task_escalated' => [
            'in_app' => ['subject' => 'Onboarding atrasado: {employee}', 'body' => 'La tarea «{title}» del ingreso de {employee} sigue sin completarse {days} días después de vencer.'],
            'email' => ['subject' => 'Onboarding atrasado: {employee}', 'body' => "Hola {name}:\n\nEn {organization}, la tarea «{title}» del ingreso de {employee} sigue sin completarse {days} días después de vencer.\n\nRevisa el proceso aquí: {link}"],
        ],
        'onboarding.probation_review' => [
            'in_app' => ['subject' => 'Evalúa el periodo de prueba de {employee}', 'body' => 'El periodo de prueba de {employee} termina el {ends_on}. Completa su evaluación y tu recomendación.'],
            'email' => ['subject' => 'Evalúa el periodo de prueba de {employee}', 'body' => "Hola {name}:\n\nEn {organization}, el periodo de prueba de {employee} termina el {ends_on}. Completa su evaluación y tu recomendación aquí: {link}"],
        ],
        'onboarding.probation_to_decide' => [
            'in_app' => ['subject' => 'Periodo de prueba por decidir: {employee}', 'body' => 'El jefe de {employee} envió la evaluación del periodo de prueba (vence el {ends_on}) con la recomendación: {recommendation}.'],
            'email' => ['subject' => 'Periodo de prueba por decidir: {employee}', 'body' => "Hola {name}:\n\nEn {organization}, el jefe de {employee} envió la evaluación del periodo de prueba (vence el {ends_on}) con la recomendación: {recommendation}.\n\nRegistra la decisión aquí: {link}"],
        ],
        'one_on_ones.commitment_overdue' => [
            'in_app' => ['subject' => 'Compromiso vencido: {commitment}', 'body' => 'El compromiso «{commitment}» de tu reunión 1:1 venció el {due_on}.'],
            'email' => ['subject' => 'Compromiso vencido: {commitment}', 'body' => "Hola {name}:\n\nEn {organization}, el compromiso «{commitment}» de tu reunión 1:1 venció el {due_on}.\n\nRevísalo aquí: {link}"],
        ],
        'one_on_ones.reminder' => [
            'in_app' => ['subject' => 'Agenda tu 1:1 con {person}', 'body' => 'Han pasado {days} días sin una reunión 1:1 con {person}.'],
            'email' => ['subject' => 'Agenda tu 1:1 con {person}', 'body' => "Hola {name}:\n\nEn {organization}, han pasado {days} días sin una reunión 1:1 con {person}. Agéndala aquí: {link}"],
        ],
        'feedback.requested' => [
            'in_app' => ['subject' => '{requester} te pide feedback', 'body' => '{requester} te pide feedback sobre {about}.'],
            'email' => ['subject' => '{requester} te pide feedback', 'body' => "Hola {name}:\n\nEn {organization}, {requester} te pide feedback sobre {about}.\n\nResponde aquí: {link}"],
        ],
        'feedback.received' => [
            'in_app' => ['subject' => 'Recibiste feedback', 'body' => '{author} te dejó feedback.'],
        ],
        'benefit.enrollment_decided' => [
            'in_app' => ['subject' => 'Tu inscripción a {benefit}: {decision}', 'body' => 'Tu inscripción al beneficio {benefit} fue {decision}.'],
            'email' => ['subject' => 'Tu inscripción a {benefit}: {decision}', 'body' => "Hola {name}:\n\nTu inscripción al beneficio {benefit} fue {decision} en {organization}.\n\nMíralo aquí: {link}"],
        ],
        'recognition.received' => [
            'in_app' => ['subject' => '{giver} reconoció a {recipients}', 'body' => '{giver} reconoció a {recipients} por {value}.'],
            'email' => ['subject' => '{giver} reconoció a {recipients}', 'body' => "Hola {name}:\n\nEn {organization}, {giver} reconoció a {recipients} por {value}.\n\nMíralo aquí: {link}"],
        ],
        'recognition.hidden' => [
            'in_app' => ['subject' => 'Tu reconocimiento fue ocultado', 'body' => 'RRHH ocultó tu reconocimiento del muro: «{reason}».'],
        ],
        'asset.assigned' => [
            'in_app' => ['subject' => 'Tienes un activo asignado: {asset}', 'body' => 'Firma el acta de entrega de {asset} en Mis activos.'],
            'email' => ['subject' => 'Tienes un activo asignado: {asset}', 'body' => "Hola {name}:\n\nFirma el acta de entrega de {asset} en Mis activos.\n\nMíralo aquí: {link}"],
        ],
        'ppe.delivery_to_sign' => [
            'in_app' => ['subject' => 'Entrega de EPP por firmar', 'body' => 'Firma la entrega de equipo de protección del {date}.'],
        ],
        'expense.submitted' => [
            'in_app' => ['subject' => 'Informe de gastos {number} por aprobar', 'body' => '{employee} envió el informe de gastos {number}.'],
            'email' => ['subject' => 'Informe de gastos {number} por aprobar', 'body' => "Hola {name}:\n\n{employee} envió el informe de gastos {number}.\n\nMíralo aquí: {link}"],
        ],
        'expense.decided' => [
            'in_app' => ['subject' => 'Tu informe de gastos {number}: {decision}', 'body' => 'Tu informe de gastos {number} fue {decision}.'],
            'email' => ['subject' => 'Tu informe de gastos {number}: {decision}', 'body' => "Hola {name}:\n\nTu informe de gastos {number} fue {decision}.\n\nMíralo aquí: {link}"],
        ],
        'advance.requested' => [
            'in_app' => ['subject' => 'Anticipo de viáticos por aprobar', 'body' => '{employee} pidió un anticipo para viajar a {destination}.'],
            'email' => ['subject' => 'Anticipo de viáticos por aprobar', 'body' => "Hola {name}:\n\n{employee} pidió un anticipo para viajar a {destination}.\n\nMíralo aquí: {link}"],
        ],
        'advance.decided' => [
            'in_app' => ['subject' => 'Tu anticipo de viáticos: {decision}', 'body' => 'Tu anticipo de viáticos fue {decision}.'],
            'email' => ['subject' => 'Tu anticipo de viáticos: {decision}', 'body' => "Hola {name}:\n\nTu anticipo de viáticos fue {decision}.\n\nMíralo aquí: {link}"],
        ],
        'advance.overdue' => [
            'in_app' => ['subject' => 'Anticipo sin rendir vencido', 'body' => 'El anticipo de {employee} debió rendirse hasta el {date}.'],
            'email' => ['subject' => 'Anticipo sin rendir vencido', 'body' => "Hola {name}:\n\nEl anticipo de {employee} debió rendirse hasta el {date}.\n\nMíralo aquí: {link}"],
        ],
    ],
    'subject_types' => [
        'report_run' => 'ejecución de reporte',
        'report_definition' => 'reporte',
        'sst_incident' => 'incidente de SST',
        'corrective_action' => 'medida correctiva',
        'occupational_exam' => 'examen médico',
        'sst_committee_meeting' => 'sesión del comité',
        'sst_committee' => 'comité de SST',
        'asset_assignment' => 'activo',
        'ppe_delivery' => 'entrega de EPP',
        'expense_report' => 'informe de gastos',
        'expense_advance' => 'anticipo de viáticos',
        'benefit_enrollment' => 'beneficio',
        'recognition' => 'reconocimiento',
        'vacation_request' => 'vacaciones',
        'permission_request' => 'permiso',
        'overtime_request' => 'horas extra',
        'expense_report' => 'gastos',
        'job_requisition' => 'requerimiento de personal',
        'position_request' => 'nueva posición',
        'compensation_change' => 'cambio de compensación',
        'shift_swap' => 'intercambio de turno',
        'certificate_request' => 'constancia',
        'other' => 'trámite',
    ],
    'invalid_variables' => 'Variables no permitidas: :vars. Usa solo: :allowed.',
    'unknown_category' => 'Tipo de aviso desconocido.',
    'mandatory_in_app' => 'Este aviso es obligatorio y no se puede desactivar en la aplicación.',
    'template_exists' => 'Ya existe una plantilla para ese aviso, canal e idioma.',
    'unsupported_channel' => 'Ese canal aún no está disponible.',
    // NOT-5 · Mensajes directos por SMS y WhatsApp (variables entre llaves).
    'messages' => [
        'people.bank_account_requested' => [
            'sms' => '{organization}: se registró la cuenta terminada en {last4} para tus pagos. Si no lo pediste, avisa a RRHH.',
            'whatsapp' => '{organization}: se registró la cuenta terminada en {last4} para tus pagos. Si no lo pediste, avisa a RRHH.',
        ],
        'people.bank_account_changed' => [
            'sms' => '{organization}: tus pagos irán a la cuenta terminada en {last4}. Si no lo pediste, avisa a RRHH.',
            'whatsapp' => '{organization}: tus pagos irán a la cuenta terminada en {last4}. Si no lo pediste, avisa a RRHH.',
        ],
        'identity.login_code' => [
            'sms' => 'GestiaHR: tu código de ingreso es {code}. Vence en {minutes} minutos. No lo compartas con nadie.',
            'whatsapp' => 'GestiaHR: tu código de ingreso es {code}. Vence en {minutes} minutos. No lo compartas con nadie.',
        ],
        'identity.activation_code' => [
            'sms' => 'GestiaHR: tu código para activar tu cuenta es {code}. Vence en {hours} horas. Ingresa con tu documento y este código.',
            'whatsapp' => 'GestiaHR: tu código para activar tu cuenta es {code}. Vence en {hours} horas. Ingresa con tu documento y este código.',
        ],
        'whatsapp.approval_requested' => [
            'sms' => '{organization}: {requester} pide vacaciones del {from} al {to} ({days} días). Responde SI {code} para aprobar o NO {code} y el motivo para rechazar.',
            'whatsapp' => '{organization}: {requester} pide vacaciones del {from} al {to} ({days} días). Responde SI {code} para aprobar o NO {code} y el motivo para rechazar.',
        ],
        'notifications.notice' => [
            'sms' => '{organization}: {title}. Ingresa para verlo: {link}',
            'whatsapp' => '{organization}: {title}. Ingresa para verlo: {link}',
        ],
    ],
    'approval_only_whatsapp' => 'Solo las plantillas de WhatsApp necesitan aprobación del proveedor.',
    'approval_reset' => 'La plantilla cambió y debe aprobarse otra vez antes de usarse en WhatsApp.',
    'sender' => [
        'invalid_address' => 'Escribe un correo válido para el remitente.',
        'nothing_to_verify' => 'La organización usa el remitente de la plataforma: no hay nada que verificar.',
        'already_verified' => 'El remitente ya está verificado.',
    ],
    'bounce' => [
        'nothing_to_clear' => 'Esta entrega no tiene una dirección rebotada que reactivar.',
        'invalid_signature' => 'La firma del proveedor no es válida.',
    ],
    // NOT-4 · El aviso push solo invita a abrir la aplicación (RN-NOT-02).
    'push' => ['title' => 'Novedad en :organization', 'body' => 'Tienes un aviso nuevo. Ábrelo en GestiaHR.'],
];
