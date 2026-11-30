<?php

namespace App\model;

use Illuminate\Database\Eloquent\Model;

class LmsQuiz extends Model
{
    protected $table = 'lms_quizzes';

    protected $guarded = [];

    protected $casts = [
        'duration_minutes' => 'integer',
        'total_marks' => 'float',
        'pass_marks' => 'float',
        'negative_marks' => 'float',
        'shuffle_questions' => 'boolean',
        'shuffle_options' => 'boolean',
        'max_attempts' => 'integer',
        'is_published' => 'boolean',
        'allow_question_flagging' => 'boolean',
        'start_time' => 'datetime',
        'end_time' => 'datetime',
    ];

    /**
     * Set the start_time attribute safely supporting HTML5 datetime-local formats
     */
    public function setStartTimeAttribute($value)
    {
        if (empty($value) || (is_string($value) && trim($value) === '')) {
            $this->attributes['start_time'] = null;
            return;
        }

        try {
            $this->attributes['start_time'] = \Carbon\Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            $this->attributes['start_time'] = null;
        }
    }

    /**
     * Set the end_time attribute safely supporting HTML5 datetime-local formats
     */
    public function setEndTimeAttribute($value)
    {
        if (empty($value) || (is_string($value) && trim($value) === '')) {
            $this->attributes['end_time'] = null;
            return;
        }

        try {
            $this->attributes['end_time'] = \Carbon\Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            $this->attributes['end_time'] = null;
        }
    }

    public function course()
    {
        return $this->belongsTo(Course::class, 'course_id');
    }

    public function chapter()
    {
        return $this->belongsTo(LmsChapter::class, 'chapter_id');
    }

    public function paper()
    {
        return $this->belongsTo(LmsQuestionPaper::class, 'paper_id');
    }

    /**
     * Resolve the linked LmsQuestionPaper whether linked via paper_id or paper.linked_quiz_id
     */
    public function resolveLinkedPaper()
    {
        if ($this->paper) {
            return $this->paper;
        }
        return LmsQuestionPaper::where('linked_quiz_id', $this->id)->first();
    }

    public function questions()
    {
        return $this->hasMany(LmsQuestion::class, 'quiz_id')->orderBy('order_index', 'asc');
    }

    public function activeQuestions()
    {
        return $this->hasMany(LmsQuestion::class, 'quiz_id')->where('is_active', true)->orderBy('order_index', 'asc');
    }

    /**
     * Get all questions for this quiz, whether directly attached or through a Question Paper
     */
    public function getExamQuestions()
    {
        if ($this->paper_id && $this->paper && $this->paper->items()->exists()) {
            $paperItems = $this->paper->items()
                ->with(['masterQuestion.options', 'section'])
                ->orderBy('order_index', 'asc')
                ->get();

            return $paperItems->map(function ($item) {
                $q = $item->masterQuestion;
                if ($q) {
                    $q = clone $q;
                    $q->paper_item_id = $item->id;
                    $q->section_id = $item->section_id;
                    $q->section_title = $item->section ? $item->section->title : null;
                    $q->section_instructions = $item->section ? $item->section->instructions : null;
                    $q->section_code = $item->section ? $item->section->section_code : null;
                    $q->custom_question_number = $item->custom_question_number;
                    if ($item->marks) {
                        $q->marks = (float)$item->marks;
                    }
                    if ($item->negative_marks !== null) {
                        $q->negative_marks = (float)$item->negative_marks;
                    }
                }
                return $q;
            })->filter()->values();
        }

        return $this->activeQuestions()->with('options')->get();
    }

    /**
     * Get accurate total count of questions attached to this quiz
     */
    public function getQuestionsCount()
    {
        $count = $this->questions()->count();
        if ($count === 0 && $this->paper_id && $this->paper) {
            return $this->paper->items()->count();
        }
        return $count;
    }

    /**
     * Synchronize questions from linked Question Paper into Quiz Questions table
     */
    public function syncQuestionsFromPaper()
    {
        $paper = $this->resolveLinkedPaper();
        if (!$paper) {
            return false;
        }

        $paperItems = $paper->items()
            ->with(['masterQuestion.options', 'section'])
            ->orderBy('order_index', 'asc')
            ->get();

        if ($paperItems->isEmpty()) {
            return false;
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($paper, $paperItems) {
            // Remove existing quiz-specific questions to ensure a clean sync
            foreach ($this->questions()->get() as $oldQ) {
                $oldQ->options()->delete();
                $oldQ->answers()->delete();
                $oldQ->delete();
            }

            $order = 0;
            $targetSet = $this->question_set ?: ($paper->paper_set ?: 'Set A');

            foreach ($paperItems as $item) {
                $sq = $item->masterQuestion;
                $snapshot = $item->snapshot;
                $qText = $item->getQuestionText();

                // Skip only if both masterQuestion and snapshot text are missing
                if (!$sq && (!$snapshot || empty($qText) || $qText === 'N/A')) {
                    continue;
                }

                $order++;

                if ($sq) {
                    $newQ = $sq->replicate();
                    $newQ->parent_question_id = $sq->id;
                } else {
                    $newQ = new LmsQuestion();
                    $newQ->parent_question_id = $item->question_id;
                    $newQ->stimulus = $item->getStimulus();
                    $newQ->explanation = $item->getExplanation();
                    $newQ->correct_answer_text = $item->getCorrectAnswerText();
                    $newQ->hints = $item->getHints();
                    $newQ->category = isset($snapshot['category']) ? $snapshot['category'] : null;
                    $newQ->chapter = isset($snapshot['chapter']) ? $snapshot['chapter'] : null;
                    $newQ->topic = isset($snapshot['topic']) ? $snapshot['topic'] : null;
                    $newQ->difficulty = isset($snapshot['difficulty']) ? $snapshot['difficulty'] : 'medium';
                    $newQ->source_reference = isset($snapshot['source_reference']) ? $snapshot['source_reference'] : null;
                }

                $newQ->quiz_id = $this->id;
                $newQ->course_id = $this->course_id;
                $newQ->set_code = $targetSet;
                $newQ->order_index = $order;
                $newQ->marks = $item->marks ?: ($sq ? ($sq->marks ?: 1.0) : 1.0);
                $newQ->negative_marks = $item->negative_marks !== null ? $item->negative_marks : ($sq ? ($sq->negative_marks ?: 0.0) : 0.0);
                $newQ->question_text = ($qText && $qText !== 'N/A') ? $qText : ($sq ? $sq->question_text : 'N/A');
                $newQ->question_type = $item->getQuestionType() ?: ($sq ? $sq->question_type : 'mcq_single');
                $newQ->is_active = true;
                $newQ->is_archived = false;
                $newQ->save();

                $options = $item->getQuestionOptions();
                if (!empty($options)) {
                    foreach ($options as $opt) {
                        $optText = is_array($opt) ? $opt['option_text'] : (isset($opt->option_text) ? $opt->option_text : '');
                        $isCorrect = is_array($opt) ? (!empty($opt['is_correct'])) : (!empty($opt->is_correct));
                        $optOrder = is_array($opt) ? (isset($opt['order_index']) ? $opt['order_index'] : 0) : (isset($opt->order_index) ? $opt->order_index : 0);
                        $newQ->options()->create([
                            'option_text' => $optText,
                            'is_correct'  => $isCorrect,
                            'order_index' => $optOrder,
                        ]);
                    }
                } elseif ($sq && $sq->options->count() > 0) {
                    foreach ($sq->options as $opt) {
                        $newOpt = $opt->replicate();
                        $newOpt->question_id = $newQ->id;
                        $newOpt->save();
                    }
                }
            }

            $this->update([
                'total_marks' => $paper->total_marks ?: $this->questions()->sum('marks')
            ]);
        });

        $this->unsetRelation('questions');
        $this->unsetRelation('activeQuestions');

        return true;
    }

    public function attempts()
    {
        return $this->hasMany(LmsQuizAttempt::class, 'quiz_id')->orderBy('created_at', 'desc');
    }

    /**
     * Check if quiz is a formal live exam
     */
    public function isLiveExam()
    {
        return $this->quiz_type === 'exam';
    }

    /**
     * Check if quiz has a scheduled start time
     */
    public function isScheduled()
    {
        return !empty($this->start_time);
    }

    /**
     * Check if exam is scheduled for future
     */
    public function isUpcoming()
    {
        return $this->start_time && \Carbon\Carbon::now()->lt($this->start_time);
    }

    /**
     * Check if exam has expired (passed end_time)
     */
    public function isExpired()
    {
        return $this->end_time && \Carbon\Carbon::now()->gt($this->end_time);
    }

    /**
     * Check if exam is active and can be taken right now
     */
    public function isLiveNow()
    {
        if (!$this->is_published) {
            return false;
        }

        $now = \Carbon\Carbon::now();
        if ($this->start_time && $now->lt($this->start_time)) {
            return false;
        }
        if ($this->end_time && $now->gt($this->end_time)) {
            return false;
        }

        return true;
    }

    /**
     * Remaining seconds until exam starts
     */
    public function getRemainingSeconds()
    {
        if (!$this->start_time) {
            return 0;
        }
        $now = \Carbon\Carbon::now();
        return $now->lt($this->start_time) ? $now->diffInSeconds($this->start_time) : 0;
    }

    /**
     * Remaining full days count
     */
    public function getRemainingDaysCount()
    {
        if (!$this->start_time) {
            return 0;
        }
        $now = \Carbon\Carbon::now();
        if ($now->gte($this->start_time)) {
            return 0;
        }
        return (int)$now->diffInDays($this->start_time);
    }

    /**
     * Human-friendly remaining time text (Bengali + English)
     */
    public function getRemainingTimeForHumans()
    {
        if (!$this->start_time) {
            return 'যেকোনো সময় উন্মুক্ত (Open)';
        }

        $now = \Carbon\Carbon::now();
        if ($now->gte($this->start_time)) {
            if ($this->end_time && $now->gt($this->end_time)) {
                return 'সময় সমাপ্ত (Closed)';
            }
            return 'লাইভ চলমান (Live Now)';
        }

        $diff = $now->diff($this->start_time);
        $parts = [];
        if ($diff->days > 0) {
            $parts[] = self::toBengaliNumber($diff->days) . ' দিন';
        }
        if ($diff->h > 0) {
            $parts[] = self::toBengaliNumber($diff->h) . ' ঘণ্টা';
        }
        if ($diff->days == 0 && $diff->i > 0) {
            $parts[] = self::toBengaliNumber($diff->i) . ' মিনিট';
        }
        if (empty($parts)) {
            $parts[] = self::toBengaliNumber(max(1, $diff->s)) . ' সেকেন্ড';
        }

        return implode(' ', $parts) . ' বাকি (' . ($diff->days > 0 ? $diff->days . 'd ' : '') . ($diff->h > 0 ? $diff->h . 'h ' : '') . ($diff->days == 0 && $diff->i > 0 ? $diff->i . 'm ' : '') . 'remaining)';
    }

    /**
     * Get formatted start time in English and Bengali
     */
    public function getFormattedStartTime()
    {
        if (!$this->start_time) {
            return 'সময় নির্ধারণ করা নেই';
        }
        return $this->start_time->format('d M Y, h:i A');
    }

    /**
     * Check if student can take/retake this quiz
     */
    public function canAttempt($studentAccountId)
    {
        if (!$this->is_published) {
            return false;
        }

        // If exam is scheduled for future, cannot attempt yet
        if ($this->isUpcoming()) {
            return false;
        }

        // If exam deadline has passed, cannot attempt
        if ($this->isExpired()) {
            return false;
        }

        if ($this->max_attempts == 0) {
            return true; // unlimited
        }

        $taken = LmsQuizAttempt::where('quiz_id', $this->id)
            ->where('student_account_id', $studentAccountId)
            ->whereIn('status', ['submitted', 'graded'])
            ->count();

        return $taken < $this->max_attempts;
    }

    /**
     * Get student's best completed attempt
     */
    public function bestAttempt($studentAccountId)
    {
        return LmsQuizAttempt::where('quiz_id', $this->id)
            ->where('student_account_id', $studentAccountId)
            ->whereIn('status', ['submitted', 'graded'])
            ->orderBy('score', 'desc')
            ->first();
    }

    /**
     * Convert digits to Bengali numerals
     */
    public static function toBengaliNumber($number)
    {
        $eng = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '.'];
        $bng = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯', '.'];
        return str_replace($eng, $bng, (string)$number);
    }

    /**
     * Convert English Set (A/B/C/D) to Bengali (ক/খ/গ/ঘ)
     */
    /**
     * Normalize Set Code to canonical letter (e.g. 'Set A' -> 'A', 'SET B' -> 'B', 'ক' -> 'A')
     */
    public static function normalizeSetCode($setCode)
    {
        $clean = strtoupper(trim((string)$setCode));
        $clean = str_replace('SET ', '', $clean);
        $clean = str_replace('SET', '', $clean);
        $clean = trim($clean);

        $bngToEng = [
            'ক' => 'A',
            'খ' => 'B',
            'গ' => 'C',
            'ঘ' => 'D',
        ];

        return isset($bngToEng[$clean]) ? $bngToEng[$clean] : ($clean ?: 'A');
    }

    /**
     * Get all database alias representations of a set code
     */
    public static function getEquivalentSetCodes($setCode)
    {
        $norm = self::normalizeSetCode($setCode);
        return [
            $norm,
            'Set ' . $norm,
            'SET ' . $norm,
            'set ' . strtolower($norm),
            self::getBengaliSetCode($norm),
        ];
    }

    public static function getBengaliSetCode($setCode)
    {
        $map = [
            'A' => 'ক', 'B' => 'খ', 'C' => 'গ', 'D' => 'ঘ',
            'SET A' => 'ক', 'SET B' => 'খ', 'SET C' => 'গ', 'SET D' => 'ঘ',
            'Set A' => 'ক', 'Set B' => 'খ', 'Set C' => 'গ', 'Set D' => 'ঘ',
            'set a' => 'ক', 'set b' => 'খ', 'set c' => 'গ', 'set d' => 'ঘ',
        ];
        return isset($map[$setCode]) ? $map[$setCode] : ($setCode ?: 'ক');
    }

    /**
     * Get distinct sets for this quiz
     */
    public function getAvailableSets()
    {
        $rawSets = LmsQuestion::where('quiz_id', $this->id)
            ->whereNotNull('set_code')
            ->where('set_code', '!=', '')
            ->distinct()
            ->pluck('set_code')
            ->toArray();

        $normalized = [];
        foreach ($rawSets as $s) {
            $norm = self::normalizeSetCode($s);
            if (!in_array($norm, $normalized)) {
                $normalized[] = $norm;
            }
        }

        return !empty($normalized) ? $normalized : ['A'];
    }
}
