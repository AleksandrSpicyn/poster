<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shots;

use App\Actions\Shots\InspectTakeAction;
use App\Data\Shots\InspectTakeData;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Models\Prompt;
use App\Models\Scene;
use App\Models\Series;
use App\Models\Shot;
use Illuminate\Http\JsonResponse;

final class InspectTakeController
{
    /**
     * Проверка готового дубля
     *
     * Инспектор сравнивает выбранные кадры с постановкой и измеряет затихание звука около размеченных реплик.
     * Результат можно использовать при ручной оценке дубля. Вызов не изменяет решение владельца.
     *
     * @group Кабинет
     * @subgroup Эпизоды
     * @authenticated
     * @bodyParam inspection_window object Интервал для более частой выборки кадров. Без него кадры распределяются по ролику.
     * @bodyParam inspection_window.start_ms integer Начало интервала от начала видео в миллисекундах. Example: 500
     * @bodyParam inspection_window.end_ms integer Конец интервала в пределах видео, строго позже начала. Example: 1500
     * @bodyParam inspect_transitions boolean Проверить весь ролик на резкие смены изображения. Для непрерывного плана эта проверка выполняется автоматически. Example: false
     * @bodyParam transcript object Распознанные слова из полной звуковой дорожки этого видео. Время относительно начала видеодорожки.
     * @bodyParam transcript.media_sha256 string SHA-256 видео, из которого получена расшифровка.
     * @bodyParam transcript.gaps_rechecked boolean Экспортёр проверил отдельные участки речи в пробелах основной расшифровки.
     * @bodyParam transcript.words object[] Слова в порядке произнесения.
     * @bodyParam transcript.words[].text string Распознанное слово.
     * @bodyParam transcript.words[].start_ms integer Начало слова в миллисекундах.
     * @bodyParam transcript.words[].end_ms integer Конец слова в миллисекундах.
     * @bodyParam transcript.words[].probability number Вероятность слова по оценке ASR от 0 до 1.
     * @response 200 {"media_id":1,"media_sha256":"a47d209fd89164be9dc48d2721edc8ebdb3ca262018e1f2aa12630de76853637","duration_ms":2000,"frame_times_ms":[0,500,1000,1500,1999],"source":"recommendation","findings":[{"kind":"staging","evidence":"Кисть пересекает край закрытой двери.","confidence":0.8,"frame_ms":500}],"action_order":{"instruction_quote":"Open the door before reaching inside.","prerequisite":"Открыть дверь","response":"Протянуть руку","status":"response_before_prerequisite","observations":[{"frame_ms":500,"prerequisite":"pending","response":"established","evidence":"Дверь закрыта, рука уже тянется внутрь."}]},"dialogue_acoustics":[{"line":1,"planned_end_ms":1200,"candidate_end_ms":1240,"delta_ms":40,"status":"candidate"}],"opening_framing":{"near_match":true,"mean_rgb_difference":1.18,"max_tile_rgb_difference":2.31,"peak_rgb_difference":20},"opening_frame":{"input_mode":"references","time_ms":0,"reference_attached":true},"intermediate_frame":{"time_ms":1000,"sampled":true,"reference_attached":false}}
     * @responseField media_id integer Идентификатор видео.
     * @responseField media_sha256 string Контрольная сумма проверенного файла.
     * @responseField duration_ms integer Длительность видеодорожки.
     * @responseField frame_times_ms integer[] Моменты воспроизведения выбранных кадров.
     * @responseField source string Происхождение автоматической рекомендации.
     * @responseField identity_reference_ids integer[] Закреплённые изображения персонажей, переданные для сверки внешности.
     * @responseField portrait_observations object[] Наблюдения по каждому приложенному портрету, если портреты доступны.
     * @responseField portrait_observations[].media_id integer Материал из входов дубля.
     * @responseField portrait_observations[].readable_frames_ms integer[] Моменты, когда можно различить черты лица.
     * @responseField portrait_observations[].evidence string Видимые детали или причина невозможности сравнения.
     * @responseField quality object Сводка по дублю. Индексы от нуля отсылают к findings, null означает отсутствие данных.
     * @responseField quality.repair_suggestions object[] Возможные локальные исправления с привязкой к исходной шкале времени. Ничего не запускают.
     * @responseField quality.repair_suggestions[].method string Метод ремонта или дополнительной проверки.
     * @responseField quality.repair_suggestions[].reason string Основание рекомендации.
     * @responseField quality.staging object Постановка, непрерывность и наблюдаемый порядок действий.
     * @responseField quality.characters object Замечания о персонажах и число доступных портретов.
     * @responseField quality.speech object Тайминг, повторы, тихие окна и замечания о звуке и артикуляции.
     * @responseField quality.editing object Возможные переходы без вспышек, в том числе внутри распознанной речи. Требуют проверки.
     * @responseField findings object[] Замечания по изображению и звуку.
     * @responseField findings[].kind string Тип дефекта.
     * @responseField findings[].frame_ms integer Момент проверенного кадра.
     * @responseField findings[].evidence string Наблюдаемые признаки дефекта.
     * @responseField findings[].confidence number Уверенность в наблюдении от 0 до 1.
     * @responseField shot_transitions object Резкие изменения соседних кадров по всей видеодорожке.
     * @responseField shot_transitions.continuous_take boolean true — требуется непрерывный план, false — разрешён монтаж, null — требование не задано.
     * @responseField shot_transitions.checked boolean Выполнен анализ или использовано измерение с тем же хешем этого дубля.
     * @responseField shot_transitions.candidates object[] Кандидаты на склейку. Пустой список означает отсутствие обнаруженных скачков; null — измерения нет.
     * @responseField shot_transitions.candidates[].previous_frame_ms integer Время предыдущего кадра.
     * @responseField shot_transitions.candidates[].frame_ms integer Время изменившегося кадра.
     * @responseField shot_transitions.candidates[].score number Оценка изменения пикселей по шкале scdet от 0 до 100.
     * @responseField shot_transitions.candidates[].possible_flash boolean Наблюдение совместимо с краткой вспышкой.
     * @responseField opening_framing object Сравнение изображений на 0 мс при доступном исходнике и близких пропорциях. RGB сравнивается без кропа на общей сетке 192×192.
     * @responseField opening_framing.near_match boolean Общая и локальная разницы ниже порогов проверки кадрирования.
     * @responseField opening_framing.mean_rgb_difference number Среднее абсолютное отклонение каналов RGB (0–255).
     * @responseField opening_framing.max_tile_rgb_difference number Наибольшее среднее отклонение каналов в блоке 16×16.
     * @responseField opening_framing.peak_rgb_difference integer Наибольшее отклонение одного канала.
     * @responseField opening_frame object Проверка отправленного стартового изображения, если установлена его роль.
     * @responseField opening_frame.input_mode string Роль изображения в запросе провайдера.
     * @responseField opening_frame.time_ms integer Момент первого кадра.
     * @responseField opening_frame.reference_attached boolean Стартовое изображение приложено к проверке.
     * @responseField intermediate_frame object Сведения о проверке запланированного промежуточного кадра.
     * @responseField intermediate_frame.time_ms integer Запланированный момент.
     * @responseField intermediate_frame.sampled boolean Момент попал в выборку.
     * @responseField intermediate_frame.reference_attached boolean Эталон приложен к проверке.
     * @responseField action_order object Проверка основной пары последовательных действий. null, если такая пара не выделена.
     * @responseField action_order.instruction_quote string Выдержка из сохранённой постановки.
     * @responseField action_order.prerequisite string Первое действие.
     * @responseField action_order.response string Ожидаемое ответное действие.
     * @responseField action_order.status string observed_in_order, response_before_prerequisite или insufficient_evidence.
     * @responseField action_order.observations object[] Наблюдения на фактически выбранных кадрах.
     * @responseField action_order.observations[].frame_ms integer Момент кадра.
     * @responseField action_order.observations[].prerequisite string Состояние первого действия (pending, established, unclear).
     * @responseField action_order.observations[].response string Состояние ответного действия в том же кадре.
     * @responseField action_order.observations[].evidence string Видимые признаки обоих состояний.
     * @responseField speech_evidence object Наличие расшифровки и повторного анализа пробелов (transcript_available, gaps_rechecked); null, если нет реплик с генерируемым звуком.
     * @responseField dialogue_repetitions object[] Последнее слово сопоставленной фразы сразу повторяется в расшифровке и выходит за её текст. Детектор ищет повторы с паузой до двух секунд и вероятностью обоих слов от 0,8. При неясной принадлежности другой реплике замечание пропускается.
     * @responseField dialogue_repetitions[].after_line integer Номер предшествующей реплики, начиная с единицы.
     * @responseField dialogue_repetitions[].word string Распознанное повторное слово.
     * @responseField dialogue_repetitions[].start_ms integer Начало повторного слова по расшифровке.
     * @responseField dialogue_repetitions[].end_ms integer Конец повторного слова по расшифровке.
     * @responseField dialogue_repetitions[].probability number Вероятность повторного слова по оценке распознавателя, от 0 до 1.
     * @responseField dialogue_timing object[] Сопоставление окон реплик с предоставленной расшифровкой по однозначным последовательностям слов.
     * @responseField dialogue_timing[].line integer Порядковый номер реплики, начиная с единицы.
     * @responseField dialogue_timing[].status string transcript_unavailable, inconclusive, outside_window или within_tolerance. Допуск по каждой границе 250 мс.
     * @responseField dialogue_timing[].planned_start_ms integer Начало реплики по сценарию.
     * @responseField dialogue_timing[].planned_end_ms integer Конец реплики по сценарию.
     * @responseField dialogue_timing[].observed_start_ms integer Начало первого уверенно распознанного слова либо null.
     * @responseField dialogue_timing[].observed_end_ms integer Конец последнего уверенно распознанного слова либо null.
     * @responseField dialogue_timing[].start_delta_ms integer Смещение начала в миллисекундах либо null.
     * @responseField dialogue_timing[].end_delta_ms integer Смещение конца в миллисекундах либо null.
     * @responseField dialogue_acoustics object[] Акустические измерения для размеченных реплик с генерируемым звуком.
     * @responseField dialogue_acoustics[].line integer Номер реплики, начиная с единицы.
     * @responseField dialogue_acoustics[].planned_end_ms integer Запланированный конец реплики.
     * @responseField dialogue_acoustics[].candidate_end_ms integer Возможный конец звуковой активности либо null.
     * @responseField dialogue_acoustics[].delta_ms integer Смещение относительно плана либо null. Положительное значение означает запаздывание.
     * @responseField dialogue_acoustics[].near_silent boolean Все измеренные отрезки по 20 мс тише −65 dBFS RMS в моно. При неполном окне или реплике короче 200 мс возвращается null. Не подтверждает наличие или отсутствие речи.
     * @responseField dialogue_acoustics[].status string candidate, inconclusive или audio_unavailable.
     * @response 422 {"message":"Интервал проверки должен находиться в пределах видео.","errors":{"inspection_window":["Интервал проверки должен находиться в пределах видео."]}}
     * @response 429 {"message":"Too Many Attempts."}
     */
    public function __invoke(Series $series, Episode $episode, EpisodeRevision $revision, Scene $scene, Shot $shot, Prompt $prompt, InspectTakeData $data, InspectTakeAction $action): JsonResponse
    {
        $dialogue = ($prompt->input_snapshot['episode_revision_id'] ?? null) === $revision->id && $prompt->shot_id === $shot->id ? $shot->dialogue : [];

        return response()->json($action->run($prompt, $series, $data->inspection_window, $dialogue, $data->transcript, $data->inspect_transitions));
    }
}
