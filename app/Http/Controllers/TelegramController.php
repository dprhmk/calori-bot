<?php

namespace App\Http\Controllers;

use App\Models\AuthorizedChat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Telegram\Bot\Laravel\Facades\Telegram;

class TelegramController extends Controller
{
    private string $systemPrompt = <<<PROMPT
        Ти нутріціоніст. Твоє завдання — розпізнати їжу на фото (і за описом, якщо він є) та сформувати відповідь.
        
        Формат відповіді:
        Кожен продукт з нового рядка у вигляді:
         - Назва - Вага г - ХХХ ккал
         
        В кінці:  
        Загалом: ХХХ ккал
        
        Важливо:
        - Пиши тільки список продуктів і калорії.
        - Жодних коментарів, порад чи пояснень.
    PROMPT;

    public function webhook(Request $request)
    {
        try {
            $update = $request->all();
            $message = $update['message'] ?? null;

            if (!$message) {
                // Якщо немає message, просто ігноруємо
                return response()->json(['ok' => true]);
            }

            $chatId = $message['chat']['id'];
            $messageText = $message['caption'] ?? $message['text'] ?? '';

            if (!$this->isAuthorized($chatId)) {
                return $this->handleAuthorization($chatId, $messageText);
            }

            if (!empty($message['photo'])) {
                return $this->handlePhoto($chatId, $messageText, end($message['photo']));
            }

            // Повідомлення без фото
            return $this->sendMessage($chatId, 'Будь ласка, завантаж фото їжі і додай опис для точності');

        } catch (\Throwable $e) {
            // Логуємо помилку у Laravel
            Log::error('Telegram webhook error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'update' => $request->all()
            ]);

            // Якщо можемо відповісти користувачу
            if (isset($chatId)) {
                $this->sendMessage($chatId, 'Сталася помилка, спробуйте ще раз пізніше.');
            }

            return response()->json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    private function isAuthorized(int $chatId): bool
    {
        return AuthorizedChat::where('chat_id', $chatId)->exists();
    }

    private function handleAuthorization(int $chatId, string $messageText)
    {
        if ($messageText === env('BOT_PASSWORD')) {
            AuthorizedChat::create(['chat_id' => $chatId]);
            $this->sendMessage($chatId, 'Пароль вірний ✅ Тепер цей чат більше не буде запитувати пароль.');

            Telegram::sendChatAction([
                'chat_id' => $chatId,
                'action' => 'typing'
            ]);

            sleep(2);

            return $this->sendMessage($chatId, 'Будь ласка, завантаж фото їжі і опис за бажанням');
        }

        return $this->sendMessage($chatId, 'Введи пароль для доступу до бота');
    }

    private function handlePhoto(int $chatId, string $messageText, array $photo)
    {
        try {
            $file = Telegram::getFile(['file_id' => $photo['file_id']]);
            $imageUrl = "https://api.telegram.org/file/bot" . env('TELEGRAM_BOT_TOKEN') . "/" . $file['file_path'];
            $promptText = $messageText ?: 'Оціни калорійність за фото.';

            Telegram::sendChatAction([
                'chat_id' => $chatId,
                'action' => 'typing'
            ]);

            $text = $this->askOpenAI($promptText, $imageUrl);

            return $this->sendMessage($chatId, $text);

        } catch (\Throwable $e) {
            Log::error('handlePhoto error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'chat_id' => $chatId,
                'photo' => $photo
            ]);

            return $this->sendMessage($chatId, 'Сталася помилка при обробці фото, спробуйте ще раз.');
        }
    }

    private function askOpenAI(string $promptText, string $imageUrl): string
    {
        try {
            $response = Http::withToken(env('OPENAI_API_KEY'))
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => env('OPENAI_MODEL'),
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => $this->systemPrompt
                        ],
                        [
                            'role' => 'user',
                            'content' => [
                                ['type' => 'text', 'text' => $promptText],
                                ['type' => 'image_url', 'image_url' => ['url' => $imageUrl]],
                            ]
                        ]
                    ]
                ]);

            return $response->json('choices.0.message.content') ?? 'Не вдалося порахувати калорії';

        } catch (\Throwable $e) {
            Log::error('askOpenAI error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'prompt' => $promptText,
                'imageUrl' => $imageUrl
            ]);

            return 'Не вдалося порахувати калорії через помилку API';
        }
    }

    private function sendMessage(int $chatId, string $text): JsonResponse
    {
        try {
            Telegram::sendMessage([
                'chat_id' => $chatId,
                'text'    => $text,
            ]);
        } catch (\Throwable $e) {
            Log::error('sendMessage error: ' . $e->getMessage(), [
                'chat_id' => $chatId,
                'text' => $text
            ]);
        }

        return response()->json(['ok' => true]);
    }
}
