<?php
declare(strict_types=1);

final class ServicioReinscripciones
{
    private const ZONA = 'America/Argentina/Buenos_Aires';

    public function __construct(private PDO $pdo) {}

    public function ventana(?string $inicio, ?DateTimeImmutable $ahora = null): array
    {
        $local = ($ahora ?? new DateTimeImmutable('now', new DateTimeZone(self::ZONA)))
            ->setTimezone(new DateTimeZone(self::ZONA));
        if ($inicio === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $inicio)) {
            return ['configurada' => false, 'abierta' => false, 'vencida' => false, 'ahora' => $local];
        }
        $desde = DateTimeImmutable::createFromFormat('!Y-m-d', $inicio, new DateTimeZone(self::ZONA));
        if (!$desde || $desde->format('Y-m-d') !== $inicio) {
            return ['configurada' => false, 'abierta' => false, 'vencida' => false, 'ahora' => $local];
        }
        $hasta = $desde->modify('+20 days');
        return [
            'configurada' => true,
            'inicio' => $desde,
            'fin' => $hasta,
            'abierta' => $local >= $desde && $local < $hasta,
            'vencida' => $local >= $hasta,
            'ahora' => $local,
        ];
    }

    public function configurarFecha(int $entidadId, int $administradorId, string $fecha, ?DateTimeImmutable $ahora = null): void
    {
        $local = ($ahora ?? new DateTimeImmutable('now', new DateTimeZone(self::ZONA)))
            ->setTimezone(new DateTimeZone(self::ZONA));
        $nueva = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha, new DateTimeZone(self::ZONA));
        if (!$nueva || $nueva->format('Y-m-d') !== $fecha || $nueva < $local->setTime(0, 0)) {
            throw new RuntimeException('Seleccioná una fecha válida que no sea anterior a hoy.');
        }

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("SELECT e.reinscripcion_inicio
                FROM entidades e JOIN usuarios u ON u.fk_entidad=e.id JOIN roles r ON r.id=u.fk_rol
                WHERE e.id=? AND u.id=? AND lower(r.nombre)='administrador'
                  AND e.tipo_entidad='publica' AND e.estado=TRUE FOR UPDATE OF e");
            $stmt->execute([$entidadId, $administradorId]);
            $fila = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$fila) throw new RuntimeException('Sólo un Administrador público puede configurar su entidad.');
            $actual = $fila['reinscripcion_inicio'];
            if (is_string($actual) && $actual !== '') {
                $ventanaActual = $this->ventana($actual, $local);
                if ($ventanaActual['abierta']) throw new RuntimeException('La campaña ya comenzó y su fecha no puede modificarse.');
                if ($ventanaActual['vencida'] && (int) $nueva->format('Y') <= (int) $ventanaActual['inicio']->format('Y')) {
                    throw new RuntimeException('La próxima campaña debe corresponder a un año posterior.');
                }
            }
            $update = $this->pdo->prepare('UPDATE entidades SET reinscripcion_inicio=? WHERE id=?');
            $update->execute([$fecha, $entidadId]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function confirmar(int $inscripcionId, int $responsableId, ?DateTimeImmutable $ahora = null): bool
    {
        $local = ($ahora ?? new DateTimeImmutable('now', new DateTimeZone(self::ZONA)))
            ->setTimezone(new DateTimeZone(self::ZONA));
        $stmt = $this->pdo->prepare("SELECT e.reinscripcion_inicio
            FROM inscripcion i JOIN modulos m ON m.id=i.fk_modulo JOIN entidades e ON e.id=m.fk_entidad
            WHERE i.id=? AND i.estado='activo' AND i.lista_espera=FALSE
              AND multipro_modulo_disponible(i.fk_modulo)
              AND (i.fk_usuario=? OR EXISTS(SELECT 1 FROM menores men WHERE men.id=i.fk_menor AND men.fk_usuario=?))");
        $stmt->execute([$inscripcionId, $responsableId, $responsableId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$fila) return false;
        $inicio = $fila['reinscripcion_inicio'];
        $ventana = $this->ventana(is_string($inicio) ? $inicio : null, $local);
        if (!$ventana['configurada'] || !$ventana['abierta']) {
            throw new RuntimeException('La confirmación no está habilitada en este momento.');
        }

        $update = $this->pdo->prepare("UPDATE inscripcion
            SET reinscripcion_confirmada_para=?, reinscripcion_confirmada_en=?
            WHERE id=? AND estado='activo' AND lista_espera=FALSE
              AND fecha::date<? AND reinscripcion_confirmada_para IS DISTINCT FROM ?");
        $update->execute([$inicio, $local->format(DateTimeInterface::ATOM), $inscripcionId, $inicio, $inicio]);
        return $update->rowCount() === 1;
    }

    public function darBaja(int $inscripcionId, int $responsableId): bool
    {
        $stmt = $this->pdo->prepare("UPDATE inscripcion i SET estado='baja'
            WHERE i.id=? AND i.estado='activo' AND i.lista_espera=FALSE
              AND (i.fk_usuario=? OR EXISTS(SELECT 1 FROM menores men WHERE men.id=i.fk_menor AND men.fk_usuario=?))");
        $stmt->execute([$inscripcionId, $responsableId, $responsableId]);
        return $stmt->rowCount() === 1;
    }

    public function darBajaVencidas(?DateTimeImmutable $ahora = null): int
    {
        $local = ($ahora ?? new DateTimeImmutable('now', new DateTimeZone(self::ZONA)))
            ->setTimezone(new DateTimeZone(self::ZONA));
        $stmt = $this->pdo->prepare("UPDATE inscripcion i SET estado='baja'
            FROM modulos m, entidades e
            WHERE m.id=i.fk_modulo AND e.id=m.fk_entidad
              AND i.estado='activo' AND i.lista_espera=FALSE
              AND e.tipo_entidad='publica' AND e.reinscripcion_inicio IS NOT NULL
              AND i.fecha::date<e.reinscripcion_inicio
              AND i.reinscripcion_confirmada_para IS DISTINCT FROM e.reinscripcion_inicio
              AND ?::date>=e.reinscripcion_inicio+20");
        $stmt->execute([$local->format('Y-m-d')]);
        return $stmt->rowCount();
    }
}
