<?php
declare(strict_types=1);

/**
 * Operaciones del mercado que tocan varias tablas a la vez:
 * compras (transacción), estadísticas e importación/exportación CSV.
 */
final class MercadoModelo
{
    /** Pasos ejecutados en la última compra, para enseñarlos en pantalla. */
    public array $traza = [];

    public function __construct(private PDO $pdo) {}

    /**
     * Un aventurero compra $cantidad unidades de un objeto.
     *
     * Son CUATRO escrituras que tienen que ocurrir todas o ninguna:
     *   1. restar el oro al aventurero
     *   2. restar el stock al objeto
     *   3. meter el objeto en su zurrón
     *   4. registrar la compra
     *
     * @param bool $conTransaccion false = versión SIN transacción (para ver el problema)
     * @param bool $forzarFallo    true  = simula un fallo justo después de cobrar el oro
     * @throws DomainException si no hay oro o stock suficiente
     * @throws PDOException     si falla la base de datos
     */
    public function comprar(int $aventureroId, int $objetoId, int $cantidad, bool $conTransaccion = true, bool $forzarFallo = false): void
    {
        $this->traza = [];
        if ($cantidad < 1) {
            throw new DomainException('La cantidad debe ser al menos 1.');
        }

        $sufijoLock = $conTransaccion ? ' FOR UPDATE' : '';

        try {
            if ($conTransaccion) {
                $this->pdo->beginTransaction();
                $this->traza[] = 'BEGIN TRANSACTION (inicio de la transacción)';
            } else {
                $this->traza[] = 'SIN transacción (cada escritura se confirma al instante)';
            }

            // b) Leer aventurero y objeto (con FOR UPDATE si hay transacción)
            $stmtAv = $this->pdo->prepare("SELECT id, nombre, oro FROM aventureros WHERE id = ?$sufijoLock");
            $stmtAv->execute([$aventureroId]);
            $aventurero = $stmtAv->fetch();
            if ($aventurero === false) {
                throw new DomainException('El aventurero seleccionado no existe.');
            }

            $stmtObj = $this->pdo->prepare("SELECT id, nombre, precio, stock FROM objetos WHERE id = ?$sufijoLock");
            $stmtObj->execute([$objetoId]);
            $objeto = $stmtObj->fetch();
            if ($objeto === false) {
                throw new DomainException('El objeto seleccionado no existe.');
            }

            $total = (int) $objeto['precio'] * $cantidad;
            $this->traza[] = sprintf(
                'Lectura%s: %s (%d oro) compra %d × %s (%d oro/ud, total %d, stock %d).',
                $conTransaccion ? ' FOR UPDATE' : '',
                $aventurero['nombre'],
                $aventurero['oro'],
                $cantidad,
                $objeto['nombre'],
                $objeto['precio'],
                $total,
                $objeto['stock']
            );

            // c) Comprobar stock y oro suficientes
            if ((int) $objeto['stock'] < $cantidad) {
                throw new DomainException("Stock insuficiente de {$objeto['nombre']} (quedan {$objeto['stock']}).");
            }
            if ((int) $aventurero['oro'] < $total) {
                throw new DomainException("{$aventurero['nombre']} no tiene oro suficiente (necesita $total y tiene {$aventurero['oro']}).");
            }
            $this->traza[] = 'Validación OK: hay stock y oro suficiente.';

            // d) Restar el oro al aventurero
            $stmt = $this->pdo->prepare('UPDATE aventureros SET oro = oro - :total WHERE id = :id');
            $stmt->execute([':total' => $total, ':id' => $aventureroId]);
            $this->traza[] = "1/4 UPDATE aventureros: cobrados $total de oro a {$aventurero['nombre']}.";

            // e) Fallo simulado tras cobrar el oro
            if ($forzarFallo) {
                throw new RuntimeException('Fallo simulado tras cobrar el oro.');
            }

            // f) Restar el stock al objeto
            $stmt = $this->pdo->prepare('UPDATE objetos SET stock = stock - :cantidad WHERE id = :id');
            $stmt->execute([':cantidad' => $cantidad, ':id' => $objetoId]);
            $this->traza[] = "2/4 UPDATE objetos: descontadas $cantidad ud. de {$objeto['nombre']}.";

            // g) Meter el objeto en el zurrón
            $stmt = $this->pdo->prepare(
                'INSERT INTO zurron (aventurero_id, objeto_id, cantidad)
                 VALUES (:a, :o, :c) AS nuevo
                 ON DUPLICATE KEY UPDATE cantidad = zurron.cantidad + nuevo.cantidad'
            );
            $stmt->execute([':a' => $aventureroId, ':o' => $objetoId, ':c' => $cantidad]);
            $this->traza[] = "3/4 INSERT/UPDATE zurron: añadidas $cantidad ud. al zurrón.";

            // h) Registrar la compra en el histórico
            $stmt = $this->pdo->prepare(
                'INSERT INTO compras (aventurero_id, objeto_id, cantidad, precio_unitario)
                 VALUES (:a, :o, :c, :p)'
            );
            $stmt->execute([
                ':a' => $aventureroId,
                ':o' => $objetoId,
                ':c' => $cantidad,
                ':p' => (int) $objeto['precio'],
            ]);
            $this->traza[] = '4/4 INSERT compras: compra registrada.';

            // i) Confirmar la transacción
            if ($conTransaccion) {
                $this->pdo->commit();
                $this->traza[] = 'COMMIT (se confirman las 4 escrituras a la vez)';
            }
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
                $this->traza[] = 'ROLLBACK (se deshacen todos los cambios por error: ' . $ex->getMessage() . ')';
            } else {
                $this->traza[] = 'ERROR sin transacción (' . $ex->getMessage() . '): los cambios anteriores quedan guardados.';
            }
            throw $ex;
        }
    }

    /** Oro gastado por cada aventurero (LEFT JOIN para incluir a quien no ha comprado). */
    public function oroGastadoPorAventurero(): array
    {
        return $this->pdo->query(
            'SELECT a.nombre, COALESCE(SUM(c.cantidad * c.precio_unitario), 0) AS gastado
               FROM aventureros a
          LEFT JOIN compras c ON c.aventurero_id = a.id
              WHERE a.usuario <> \'admin\'
           GROUP BY a.id, a.nombre
           ORDER BY gastado DESC'
        )->fetchAll();
    }

    public function ultimasCompras(int $limite = 10): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.fecha, a.nombre AS aventurero, o.nombre AS objeto,
                    c.cantidad, c.precio_unitario, c.cantidad * c.precio_unitario AS total
               FROM compras c
               JOIN aventureros a ON a.id = c.aventurero_id
               JOIN objetos o     ON o.id = c.objeto_id
           ORDER BY c.fecha DESC, c.id DESC
              LIMIT :limite'
        );
        // LIMIT necesita un entero: con bindValue + PARAM_INT funciona tenga o no
        // activada la emulación de sentencias preparadas
        $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Importa (o actualiza) objetos desde un CSV separado por ';'
     * Cabecera esperada: nombre;tipo;rareza;precio;stock;descripcion
     *
     * Todo el fichero va en UNA transacción: si una línea es incorrecta,
     * no se importa ninguna.
     *
     * @return array{insertados:int, actualizados:int, errores:list<string>}
     */
    public function importarCsv(string $ruta): array
    {
        $resultado = ['insertados' => 0, 'actualizados' => 0, 'errores' => []];
        $esperada  = ['nombre', 'tipo', 'rareza', 'precio', 'stock', 'descripcion'];

        $f = fopen($ruta, 'r');
        if ($f === false) {
            throw new RuntimeException('No se pudo abrir el fichero CSV.');
        }

        try {
            $cabecera = fgetcsv($f, null, ';', '"', '');
            if ($cabecera === false) {
                throw new DomainException('El fichero CSV está vacío.');
            }
            if (isset($cabecera[0])) {
                $cabecera[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cabecera[0]);
            }
            $cabecera = array_map(static fn ($col): string => trim((string) $col), $cabecera);
            if ($cabecera !== $esperada) {
                throw new DomainException(
                    'Cabecera no válida. Se esperaba: ' . implode(';', $esperada)
                );
            }

            $stmt = $this->pdo->prepare(
                'INSERT INTO objetos (nombre, tipo, rareza, precio, stock, descripcion)
                 VALUES (:nombre, :tipo, :rareza, :precio, :stock, :descripcion) AS n
                 ON DUPLICATE KEY UPDATE
                     tipo        = n.tipo,
                     rareza      = n.rareza,
                     precio      = n.precio,
                     stock       = n.stock,
                     descripcion = n.descripcion'
            );

            $this->pdo->beginTransaction();
            $numLinea = 1;

            while (($campos = fgetcsv($f, null, ';', '"', '')) !== false) {
                $numLinea++;
                if ($campos === [null]) {
                    continue;
                }
                if (count($campos) !== count($esperada)) {
                    $resultado['errores'][] = "Línea $numLinea: número de columnas incorrecto.";
                    continue;
                }

                [$d, $erroresLinea] = ObjetoModelo::validar(array_combine($esperada, $campos));
                if ($erroresLinea !== []) {
                    $resultado['errores'][] = "Línea $numLinea: " . implode(' ', $erroresLinea);
                    continue;
                }

                if ($resultado['errores'] === []) {
                    $stmt->execute([
                        ':nombre'      => $d['nombre'],
                        ':tipo'        => $d['tipo'],
                        ':rareza'      => $d['rareza'],
                        ':precio'      => $d['precio'],
                        ':stock'       => $d['stock'],
                        ':descripcion' => $d['descripcion'] === '' ? null : $d['descripcion'],
                    ]);
                    $afectadas = $stmt->rowCount();
                    if ($afectadas === 1) {
                        $resultado['insertados']++;
                    } elseif ($afectadas === 2) {
                        $resultado['actualizados']++;
                    }
                }
            }

            if ($resultado['errores'] !== []) {
                $this->pdo->rollBack();
                $resultado['insertados'] = 0;
                $resultado['actualizados'] = 0;
            } else {
                $this->pdo->commit();
            }
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        } finally {
            fclose($f);
        }

        return $resultado;
    }
}
