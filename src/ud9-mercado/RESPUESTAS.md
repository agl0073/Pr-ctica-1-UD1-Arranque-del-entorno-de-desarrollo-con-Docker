# Respuestas y documentación · UD9 Mercado del Gremio

## Paso 2 · Consultas con filtros (notas de comprobación)

- **¿Por qué en `ORDER BY` no se puede usar un marcador de parámetro (`:orden` o `?`)?**
  Los parámetros de una sentencia preparada solo sustituyen **valores literales** (cadenas, números…), nunca identificadores SQL como nombres de columnas, tablas o palabras clave (`ASC`/`DESC`). Si se pasara `'precio DESC'` como parámetro, MySQL lo trataría como un literal de texto constante y no ordenaría por la columna real. Por eso se valida mediante una **lista blanca** (`ObjetoModelo::ORDENES`).
- **¿Qué ocurre al pasar `?orden=nombre;DROP TABLE objetos` en la URL?**
  No ocurre ninguna inyección: como `'nombre;DROP TABLE objetos'` no existe como clave en `self::ORDENES`, el operador `??` devuelve el valor por defecto `self::ORDENES['nombre']` (`'nombre ASC'`), ignorando la entrada maliciosa y ordenando por nombre.

---

## Paso 3 · Modos de fetch

1. **Con `FETCH_NUM`, ¿qué índice tiene la primera columna? El temario dice `$row[1]`: ¿es correcto?**
   **No, es incorrecto.** En PHP los arrays indexados numéricamente empiezan en `0`, por lo que con `PDO::FETCH_NUM` la primera columna está en `$row[0]` y la segunda en `$row[1]`. (El temario confunde la indexación de PHP con posiciones 1-based).
2. **¿Qué modo usarías para rellenar un `<select>` con `id` y `nombre`?**
   `PDO::FETCH_KEY_PAIR` usando `fetchAll(PDO::FETCH_KEY_PAIR)` sobre una consulta con exactamente dos columnas (`SELECT id, nombre FROM ...`). Devuelve un array asociativo `[id => nombre]` listo para recorrer en un `<select>`.

---

## Paso 4 · Alta, modificación y baja (notas de comprobación)

- **Al crear `Martillo <b>de</b> Thor`, se ve con las etiquetas como texto en lugar de negrita. ¿Qué función lo consigue?**
  La función auxiliar `e()` definida en `src/funciones.php`, que aplica `htmlspecialchars((string) $texto, ENT_QUOTES, 'UTF-8')` convirtiendo `<` y `>` en `&lt;` y `&gt;` para evitar ataques XSS.
- **Al editar un objeto sin cambiar ningún dato sale *"No había nada que cambiar"*. ¿Qué ha devuelto `rowCount()`?**
  Ha devuelto `0`. En MySQL con PDO (sin `MYSQL_ATTR_FOUND_ROWS`), `rowCount()` tras un `UPDATE` indica el número de filas **efectivamente modificadas**, no las filas encontradas por el `WHERE`.

---

## Paso 5 · Inyección SQL y login seguro

Explicación de por qué funcionan los dos ataques en el **login inseguro** (tabla `legado_usuarios`, donde la consulta se construye concatenando cadenas):

```sql
SELECT id, usuario FROM legado_usuarios
 WHERE usuario = '$usuario' AND password = '$clave'
```

1. **Usuario `admin' -- ` (con espacio al final) y cualquier contraseña:**
   La consulta resultante es:
   ```sql
   SELECT id, usuario FROM legado_usuarios
    WHERE usuario = 'admin' -- ' AND password = '...'
   ```
   La comilla `'` cierra el literal de `usuario` después de `admin` y `-- ` (con espacio obligatorio en MySQL) convierte el resto de la sentencia —incluida la comprobación de `AND password = '...'`— en un **comentario SQL** que MySQL ignora. Por tanto, devuelve directamente la fila de `admin` sin comprobar la contraseña.

2. **Contraseña `' OR '1'='1` (con cualquier usuario, o dejando el usuario vacío):**
   La consulta resultante es:
   ```sql
   SELECT id, usuario FROM legado_usuarios
    WHERE usuario = '' AND password = '' OR '1'='1'
   ```
   Por precedencia de operadores en SQL, `AND` se evalúa antes que `OR`: `(usuario = '' AND password = '') OR ('1'='1')`. Como `'1'='1'` es **siempre verdadero** para todas las filas de la tabla, el `WHERE` se cumple y `fetch()` devuelve el primer registro de `legado_usuarios` (normalmente `admin`, id 1) sin conocer su contraseña.

3. **Por qué no entran en el login seguro:**
   `AventureroModelo::login()` usa una **sentencia preparada** (`WHERE usuario = ?`), de modo que MySQL trata literalmente `admin' -- ` como una cadena de texto que debe coincidir con el campo `usuario` (ningún usuario se llama así). Además, la contraseña nunca se compara en SQL, sino en PHP con `password_verify()` frente al hash almacenado (`password_hash`).

---

## Paso 6 · Transacciones (`Simular fallo` + `SIN transacción`)

- **¿Qué ha pasado al marcar *Simular fallo* y *Hacerlo SIN transacción*?**
  Sin `beginTransaction()`, MySQL trabaja en modo **autocommit**: cada sentencia SQL se confirma de forma definitiva e independiente nada más ejecutarse.
  Al lanzar la excepción simulada justo después del primer `UPDATE` (`UPDATE aventureros SET oro = oro - :total`), el descuento de oro ya se había confirmado en disco; las tres escrituras siguientes (restar `stock`, insertar en `zurron` y registrar en `compras`) no llegan a ejecutarse, y tampoco existe una transacción abierta sobre la que hacer `rollBack()`.
  **Resultado:** el aventurero (Lío) **pierde el oro** pero **no recibe el objeto ni queda registro de la compra**. Con transacción (`beginTransaction()`, `SELECT ... FOR UPDATE`, `commit()` y `rollBack()` en el `catch`), o se aplican las cuatro escrituras juntas o se deshacen todas ante cualquier error.

---

## Capturas de pantalla

### Paso 1 · Conexión PDO (`01_conexion.php`)
![Paso 1 · Conexión PDO](img/Paso%201.png)

### Paso 2 · Catálogo con filtros (`02_catalogo.php`)
![Paso 2 · Catálogo con filtros](img/Paso%202.png)

### Paso 4 · CRUD de objetos (`04_objetos.php`)
![Paso 4 · CRUD de objetos](img/Paso%204.png)

### Paso 5 · Login seguro e inyección (`05_login.php`)
![Paso 5 · Login seguro e inyección](img/paso%205.png)

### Paso 6 · Compra con transacción (`06_comprar.php`)
![Paso 6 · Compra con transacción](img/paso%206.png)

### Paso 7 · Importación CSV (`07_csv.php`)
![Paso 7 · Importación CSV](img/paso%207.png)

---

## Reflexión final

- **Qué me ha costado más y cómo lo he resuelto:**
  Las dos partes que más me han costado de la práctica han sido el **Paso 6 (transacciones en `comprar()`)** y el **Paso 7 (importación CSV en `importarCsv()`)**:

  1. **Control de la transacción y los dos modos en `comprar()`:** Al principio resultaba fácil olvidar relanzar la excepción (`throw $ex;`) después del `rollBack()` o no distinguir bien cuándo aplicar `FOR UPDATE` y cuándo no según `$conTransaccion`. Si no se relanza la excepción, `06_comprar.php` interpreta que todo ha ido bien y muestra *"Compra realizada."* aunque se haya deshecho la operación. Lo resolví estructurando todo el bloque dentro de un `try/catch (Throwable $ex)`, añadiendo `FOR UPDATE` solo cuando hay transacción activa, comprobando `$this->pdo->inTransaction()` antes de hacer `rollBack()` y registrando cada paso en `$this->traza[]` tanto en éxito como en error para ver claramente en pantalla lo que ocurre en cada prueba.
  2. **Importación CSV con BOM, validación completa y `rowCount()`:** En `importarCsv()` costó ajustar tres detalles a la vez: limpiar el BOM UTF-8 (`\xEF\xBB\xBF`) de la primera columna de la cabecera para que coincidiera con `$esperada`, recorrer todo el fichero validando con `ObjetoModelo::validar()` para informar de **todos** los errores con su número de línea antes de hacer `rollBack()`, y entender que en MySQL `INSERT ... ON DUPLICATE KEY UPDATE` hace que `rowCount()` devuelva `1` cuando inserta una fila nueva y `2` cuando actualiza una existente. Asegurando además el `fclose($f)` dentro de un bloque `finally`, la importación quedó limpia tanto para el CSV correcto como para el erróneo.

---

## Declaración de uso de IA

Se ha utilizado asistencia de IA para implementar los métodos de acceso a datos con PDO en `src/Conexion.php`, `modelo/ObjetoModelo.php`, `modelo/AventureroModelo.php` y `modelo/MercadoModelo.php`, así como para redactar y revisar la documentación en `RESPUESTAS.md`.
