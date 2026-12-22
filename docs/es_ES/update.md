# Centro de actualizaciones
**Ajustes → Sistema → Centro de actualizaciones**


El **centro de actualizaciones** permite actualizar todas las funcionalidades de Jeedom, incluyendo el software básico (core) y sus complementos.
Hay disponibles otras funciones de gestión de extensiones (eliminar, reinstalar, comprobar, etc.).


## Funciones de la página

En la parte superior de la página, independientemente de la pestaña, se encuentran los botones de control.

La fecha de la última comprobación aparece en la parte superior izquierda de la página. Al abrir la aplicación, Jeedom vuelve a iniciar la búsqueda si han pasado más de dos horas desde la última. El botón **Comprobar actualizaciones** permite iniciarla en cualquier momento.

Jeedom te avisa de las nuevas versiones de los complementos. Tú decides cuándo instalarlas. Para actualizar un solo complemento, haz clic en **Actualizar** en su fila. Para actualizar varios, utiliza el botón de la parte superior de la página y marca **Actualizar los complementos**. A partir de la versión 4.7, esta casilla viene desmarcada por defecto.

El botón **Guardar** debe utilizarse cuando modifiques las opciones de la tabla que aparece más abajo, para indicar que no se actualicen determinados complementos si es necesario.

## Actualización a Jeedom 4.7

- **Market** — Tras la actualización, vuelve a iniciar sesión en tu cuenta en **Ajustes → Sistema → Configuración → Actualizaciones/Market**.
- **Node.js** — Jeedom 4.7 instala Node.js 22 si es necesario para mantener la compatibilidad con los dispositivos Luna que funcionan con Debian 11. Si ya tienes Node.js 24, puedes conservarlo.
- **Docker** — Las imágenes oficiales se publican para las versiones estables. La disponibilidad del canal de pruebas `release` en Jeedom no activa la publicación de una imagen de Docker 4.7.

## Actualizar el Core

El botón **Actualizar** permite actualizar el Core, los complementos o ambos.
Una vez que hayas hecho clic en él, aparecerán estas opciones:
- **Hacer una copia de seguridad antes**: Realiza una copia de seguridad de Jeedom antes de llevar a cabo la actualización. La copia de seguridad se realiza únicamente de forma local (ni en Market ni en Samba).
- **Actualizar los complementos**: Permite incluir los complementos en la actualización.
- **Actualizar el núcleo**: Permite incluir el núcleo de Jeedom (el Core) en la actualización.

- **Modo forzado**: Realiza la actualización en modo forzado, es decir, que, aunque se produzca un error, Jeedom continuará y no restaurará la copia de seguridad. (¡Este modo desactiva la copia de seguridad!).
- **Actualización que hay que volver a aplicar**: Permite volver a aplicar una actualización. (Nota: No todas las actualizaciones se pueden volver a aplicar.)

> **Importante**
>
> Antes de una actualización, por defecto, Jeedom realizará una copia de seguridad. En caso de que surja algún problema durante la aplicación de una actualización, Jeedom restaurará automáticamente la copia de seguridad realizada justo antes. Este principio solo es válido para las actualizaciones de Jeedom y no para las actualizaciones de los complementos.

> **Consejo**
>
> Puedes forzar una actualización de Jeedom, aunque este no te la proponga.

## Pestañas «Core» y «Plugins»

La tabla muestra las versiones del Core y de los complementos instalados.

Los complementos tienen una insignia junto a su nombre que indica su versión: de color verde si es *estable*, naranja si es *beta* u otro.

- **Estado**: OK o NOK.
- **Nombre**: Nombre y procedencia del complemento
- **Versión**: Indica la versión concreta del Core o del plugin.
- **Opciones**: Marca esta casilla si no deseas que este complemento se actualice durante la actualización general (botón **Actualizar**).

En cada línea, puedes utilizar las siguientes funciones:

- **Reinstalar**: Fuerza la reinstalación.
- **Eliminar**: Permite desinstalarlo.
- **Comprobar**: Consulta la fuente de actualizaciones para saber si hay alguna nueva disponible.
- **Actualizar**: Permite actualizar el elemento (si hay una actualización disponible).
- **Registro de cambios**: Permite acceder a la lista de cambios de la actualización.

> **Importante**
>
> Si el registro de cambios está vacío pero, aun así, hay una actualización, significa que se ha actualizado la documentación. Por lo tanto, no es necesario preguntar al desarrollador por los cambios, ya que no tiene por qué haberlos. (A menudo se trata de una actualización de la traducción o de la documentación).
> El desarrollador del complemento también puede, en algunos casos, realizar correcciones de errores sencillas, que no requieren necesariamente actualizar el registro de cambios.

> **Consejo**
>
> Cuando inicias una actualización, aparece una barra de progreso encima del panel. Evita realizar otras acciones durante la actualización.

## Pestaña «Información»

Durante la actualización o una vez finalizada, esta pestaña permite consultar en tiempo real el registro de dicha actualización.

> **Nota**
>
> Este registro suele terminar con *[END UPDATE SUCCESS]*. Es posible que aparezcan algunas líneas de error en este tipo de registro; sin embargo, salvo que surja un problema real tras la actualización, no siempre es necesario ponerse en contacto con el servicio de asistencia por este motivo.

## Actualización mediante la línea de comandos

Es posible actualizar Jeedom directamente a través de SSH.
Una vez conectado, este es el comando que hay que ejecutar:

```sudo php /var/www/html/install/update.php```

Les paramètres possibles sont :

- **mode** : `force`, pour lancer une mise à jour en mode forcé (ne tient pas compte des erreurs).
- **version** : Suivi du numéro de version, pour ré-appliquer les changements depuis cette version.

Voici un exemple de syntaxe pour faire une mise à jour forcée en ré-appliquant les changements depuis la 4.0.04 :

```sudo php  /var/www/html/install/update.php mode=force version=4.0.04```

Atención: tras una actualización mediante la línea de comandos, hay que volver a aplicar los permisos a la carpeta de Jeedom:

```sudo chown -R www-data:www-data /var/www/html```
