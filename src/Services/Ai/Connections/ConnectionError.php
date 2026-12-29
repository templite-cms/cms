<?php

namespace Templite\Cms\Services\Ai\Connections;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

final class ConnectionError extends RuntimeException implements ShouldntReport
{
    public static function validIncident(mixed $id): bool
    {
        return is_string($id) && preg_match('/\Ai_[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $id);
    }

    public function __construct(public readonly string $reason = 'UNAVAILABLE', mixed $incidentId = null, public readonly ?int $retryAfter = null)
    {
        if (in_array($reason, ['UNSAFE_INPUT', 'CONNECTION_SUSPENDED'], true) && self::validIncident($incidentId)) {
            parent::__construct("Подключение приостановлено из-за риска утечки секретов. Для пересмотра сообщите поддержке Templite только номер инцидента $incidentId.");

            return;
        }

        parent::__construct(match ($reason) {
            'INVALID_CHALLENGE' => 'Проверьте код или запросите новый.',
            'CHALLENGE_CONSUMED' => 'Код уже использован. Запросите новый.',
            'RATE_LIMITED' => 'Слишком много попыток. Попробуйте через минуту.',
            'MASTER_KEY' => 'Проверьте мастер-ключ Templite AI и его версию на сервере сайта.',
            'CONNECTION_SUSPENDED' => 'Подключение приостановлено. Обратитесь в поддержку Templite.',
            'ACCESS_DENIED' => 'Нет доступа к подключению.',
            'INVALID_TOKEN', 'TOKEN_EXPIRED' => 'Подключение недоступно. Войдите снова.',
            'INACTIVE' => 'Подключение неактивно. Выберите плательщика вручную.',
            'PAYER_CHANGED' => 'Плательщик изменился. Подтвердите выбор заново.',
            'INVALID_REQUEST' => 'Проверьте условия подключения и лимит.',
            'REVOKE_FAILED' => 'Отзыв не подтверждён. Повторите попытку или проверьте подключение в кабинете владельца.',
            'GRANT_DENIED' => 'Разрешение задачи недоступно. Проверьте права и подтвердите продолжение.',
            'ESTIMATE_EXPIRED', 'ESTIMATE_USED' => 'Запросите новую оценку задачи.',
            'UNSUPPORTED_VERSION' => 'Версия каталога инструментов изменилась или недоступна. Запросите новую оценку.',
            'IMPORT_REJECTED' => 'Файл не прошёл проверку адреса, формата, содержимого или размера.',
            'ISOLATION_UNAVAILABLE' => 'Изолированный обработчик недоступен. Команда не выполнена.',
            'PAGE_CHANGED' => 'Страница или блок изменились. Запросите новую оценку.',
            'REVIEW_CHANGED' => 'Версия изменилась. Сравните изменения ещё раз.',
            'REVIEW_UNAVAILABLE' => 'Этот ход не завершён или остановлен. Применение недоступно.',
            'SHARED_INVALID' => 'CMS отклонила правку общих данных. Проверьте поля и выбранные объекты.',
            'CODE_INVALID' => 'Предложенный код не прошёл проверку CMS. Исходные файлы сохранены без изменений.',
            'CODE_UNCHANGED' => 'Предложение совпадает с текущим кодом.',
            'NO_BLOCK_CATEGORY' => 'Создайте категорию блоков перед добавлением нового типа.',
            'NO_COFFEE_BLOCK' => 'Нужен блок coffee-intro с текстовым полем text.',
            'REQUEST_CONFLICT' => 'Параметры подтверждения изменились. Запросите новую оценку.',
            'OUTCOME_UNKNOWN' => 'Не удалось подтвердить результат шага. Проверьте расход перед новым запуском.',
            'RESULT_UNAVAILABLE' => 'Шаг уже обработан. Повторно получить текст нельзя. Проверьте расход.',
            'INVALID_TOOL_ARGUMENTS' => 'Модель передала неверные параметры. Команды этого шага не выполнены.',
            'INVALID_MODEL_RESPONSE' => 'Модель вернула ответ в неподдерживаемом формате. Команды этого шага не выполнены.',
            'UNSAFE_OUTPUT' => 'Ответ не прошёл проверку. Проверьте уже выполненные действия в истории.',
            'UNSAFE_INPUT' => 'Проверьте поля и исключите опасные инструкции. Шаг остановлен до обращения к модели.',
            'PERSONAL_DATA_DETECTED' => 'Исключите персональные данные из сообщения или данных страницы.',
            'SECRET_DETECTED' => 'Исключите пароли и ключи из сообщения или данных страницы.',
            'OFF_TOPIC' => 'Ассистент помогает с задачами по сайту.',
            'DRAFT_REQUIRED' => 'Эта операция доступна только в черновике страницы.',
            'NEW_CHAT' => 'Этот диалог связан с другим подключением. Начните новый диалог.',
            'PAYLOAD_TOO_LARGE' => 'Сократите сообщение или начните новый диалог.',
            'SERVICE_UNAVAILABLE' => 'Проверка данных недоступна. Передача остановлена.',
            'PROVIDER_FAILED' => 'Модель не вернула результат. Проверьте расход перед новым запуском.',
            'BUDGET_EXCEEDED' => 'На следующий шаг не хватает доступных единиц. Проверьте баланс и лимит подключения.',
            default => 'Не удалось получить подтверждение от Templite AI. Попробуйте ещё раз.',
        });
    }

    public function render(): JsonResponse
    {
        $status = match ($this->reason) {
            'ACCESS_DENIED', 'CONNECTION_SUSPENDED' => 403,
            'IMPORT_REJECTED', 'INVALID_REQUEST', 'INVALID_CHALLENGE', 'SECRET_DETECTED', 'PERSONAL_DATA_DETECTED',
            'OFF_TOPIC', 'UNSAFE_INPUT', 'UNSAFE_OUTPUT', 'INVALID_MODEL_RESPONSE', 'CODE_INVALID', 'SHARED_INVALID', 'CODE_UNCHANGED' => 422,
            'PAYLOAD_TOO_LARGE' => 413,
            'RATE_LIMITED' => 429,
            'ISOLATION_UNAVAILABLE', 'UNAVAILABLE', 'REVOKE_FAILED', 'SERVICE_UNAVAILABLE' => 503,
            default => 409,
        };

        return response()->json(['success' => false, 'message' => $this->getMessage(), 'code' => $this->reason],
            $status, ['Cache-Control' => 'no-store']);
    }
}
