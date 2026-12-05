<?php
declare(strict_types=1);

namespace App\Model {
    class User { public int $id = 1; }
    class Attempt {}
    class MistakeStudent {
        public static function query(): self { return new self(); }
        public function where(...$filters): self { return $this; }
        public function first(): self { return $this; }
    }
    class Question {
        public array $options = ['A', 'B', 'C', 'D', 'E'];
        public string $module_name = 'test';
        public function __construct(public int $id, public string $answer, public string $score) {}
        public static function query(): object {
            return new class extends \ArrayIterator {
                public function where(...$filters): self { return $this; }
                public function get(): self { return $this; }
                public function isEmpty(): bool { return $this->count() === 0; }
                public function sum(string $field): float { return array_sum(array_column($this->getArrayCopy(), $field)); }
                public function __construct() {
                    parent::__construct([new Question(1, 'ACE', '2.2'), new Question(2, 'BD', '2.2')]);
                }
            };
        }
    }
}
namespace App\Service {
    use App\Model\{MistakeStudent, Question};
    class MistakeAccountService {}
    class MistakeService {
        public array $collected = [];
        public function collectWrongChoice(MistakeStudent $student, Question $question, string $chosen): bool {
            $this->collected[$question->id] = $chosen;
            return true;
        }
    }
}
namespace {
    use App\Model\{Attempt, User};
    use App\Service\{MistakeAccountService, MistakeService, StudyService};
    require __DIR__ . '/../src/Service/StudyService.php';

    $mistakes = new MistakeService();
    $service = new class(new MistakeAccountService(), $mistakes) extends StudyService {
        public function recordAttempt(User $user, string $source, string $sourceRef, string $questionRef,
            string $module, string $chosen, string $correct): Attempt { return new Attempt(); }
    };
    $user = new User();
    $partial = $service->recordPaperSession($user, 'test', [1 => 'AC', 2 => 'DB']);
    $complete = $service->recordPaperSession($user, 'test', [1 => 'e,a,C,e', 2 => 'DB']);
    $cases = [
        'missing E is wrong and collected' => $partial['wrong'] === 1 && $mistakes->collected === [1 => 'AC'],
        'fractional credit for one answer' => $partial['score'] == 2.2,
        'all correct including reordered E' => $complete['right'] === 2,
        'fractional credit for both answers' => $complete['score'] == 4.4,
        'fractional paper total' => $complete['totalScore'] == 4.4,
    ];
    foreach ($cases as $label => $passed) {
        echo ($passed ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
    }
    exit(in_array(false, $cases, true) ? 1 : 0);
}
