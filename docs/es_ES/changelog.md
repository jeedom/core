# Registro de cambios de Jeedom V4.7

## 4.7.0

>**IMPORTANTE**
>
>Haz una copia de seguridad antes de actualizar.\
>Jeedom 4.7 funciona con Debian 11, 12 y 13. Dado que Debian 11 ya no recibe mantenimiento, te recomendamos que actualices a Debian 12 o 13.

### Novedades

- **Nueva página de inicio de sesión**, con un procedimiento para **contraseña olvidada**: se puede solicitar un enlace de restablecimiento directamente desde la página de inicio de sesión
- **Registro de auditoría**: un nuevo registro recoge las acciones realizadas por y sobre los usuarios *(inicios y cierres de sesión, cambios de contraseña o de clave API, creación y eliminación de usuarios…)*
- **Dispositivos registrados**: ahora se puede ajustar su periodo de validez
- **Actualizaciones de seguridad de Debian**: se pueden instalar automáticamente desde Ajustes → Sistema → Configuración → SO/BD
- **Compatibilidad con Debian 13** *(Trixie)*
- **Historial**: un modo de retención permite reducir los valores almacenados en un comando *(por ejemplo, conservar solo el último valor del día para un contador de electricidad, gas o agua)*
- **Gráficos**: nueva versión de la biblioteca gráfica y actualización en tiempo real más fiable *(se mantiene el zoom y se ajusta la escala)*
- **Complementos**: nueva ventana para añadir complementos. Durante una actualización global, los complementos ya no aparecen marcados por defecto.
- **Página de actualizaciones**: botones e iconos armonizados, notificación de actualización actualizada tras cada acción
- **Página de salud**: diagnósticos revisados y aviso si la versión del núcleo seleccionada ya no existe
- **Dependencias de los complementos**: Jeedom espera a que finalicen las actualizaciones automáticas del sistema en lugar de dar un error. En caso de bloqueo, hay un botón «Desbloquear APT» disponible en Ajustes → Sistema → Configuración → SO/BD.
- Nuevos logotipos de Jeedom

### Lo que debes saber antes de actualizar

- **Widgets de información de tipo texto**: por motivos de seguridad, ya no se interpreta el código HTML que contienen. Un widget que mostraba texto con formato puede cambiar de aspecto
- **Widgets de botón con imagen**: las imágenes deben ser imágenes reales, de un máximo de 10 MB, y estar almacenadas en Jeedom o en una dirección web
- **API**: los permisos del perfil de usuario ahora se aplican en todas partes. Un acceso a la API con un perfil limitado puede ser denegado en casos en los que antes se permitía.
- **Objetos**: se ha eliminado el parámetro «Nombre que se mostrará»
- **Diseños**: se han corregido los widgets duplicados en las zonas de paso del cursor y de clic. Comprueba la posición de tus widgets en estas zonas
- **Batería**: se han revisado los estados y los mensajes relacionados con el nivel de batería
- **Eliminado**: la actualización del sistema y de los paquetes desde Jeedom *(sustituida por las actualizaciones de seguridad de Debian)*, el envío de historiales a InfluxDB y la compatibilidad con el servidor web nginx
- **Contraseñas**: se ha reforzado su almacenamiento. La conversión se realizará automáticamente la próxima vez que inicies sesión, sin que tengas que hacer nada.

### Correcciones

- **Actualizaciones**: Jeedom siempre se reinicia al finalizar una actualización
- **Escenarios**: un tiempo de espera no válido en un bloque «En» ya no ejecuta las acciones de forma inmediata. Se han corregido los tiempos de espera con decimales, la cancelación de acciones programadas y los desencadenantes seguidos de un espacio.
- **Variables y resúmenes**: valores y notificaciones actualizados correctamente
- **Copias de seguridad**: las copias de seguridad de gran volumen en la nube ya no fallan por falta de espacio, y la copia de seguridad del día ya no se elimina cuando se alcanza el tamaño máximo
- **Dependencias de los complementos**: ya no se producen bloqueos cuando un complemento instala otro, o cuando se detiene el programador del sistema
- **Puertos serie**: solo se muestran los dispositivos que están realmente presentes
- **Acceso externo**: la dirección ya no muestra «http:» tras la activación del DNS de Jeedom
- **Autenticación de dos factores**: el código QR aparece en todos los routers
- **Tareas programadas**: ya no se ignoran en algunas instalaciones
- **Inicio**: Jeedom se inicia correctamente aunque la base de datos tarde en estar lista
- **Interfaz**: selector de iconos completo con una función de búsqueda mejorada, nombres de los idiomas en su propio idioma, documentación disponible en tu idioma y apóstrofos que se muestran correctamente en los mensajes
- **Seguridad**: se han corregido varias vulnerabilidades *(acceso a escenarios y ajustes confidenciales, inyección de comandos, datos de los usuarios, vulnerabilidades de PHP)*
- Muchas otras correcciones y optimizaciones

>**INFORMACIÓN**
>
>La lista completa de cambios, dirigida a los desarrolladores, está disponible en los [notas de la versión](https://github.com/jeedom/core/blob/master/docs/release-notes.md){:target="_blank"}.
