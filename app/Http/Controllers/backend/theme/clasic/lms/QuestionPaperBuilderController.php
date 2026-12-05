<?php

namespace App\Http\Controllers\backend\theme\clasic\lms;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\model\LmsQuestionPaper;
use App\model\LmsQuestionPaperSection;
use App\model\LmsQuestionPaperItem;
use App\model\LmsQuestion;
use App\model\LmsQuestionOption;
use App\model\LmsQuiz;
use App\model\Course;
use Illuminate\Support\Facades\DB;
use Exception;

class QuestionPaperBuilderController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * List all Question Papers
     */
    public function index(Request $request)
    {
        $query = LmsQuestionPaper::with(['course', 'sections', 'items'])->latest('id');

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('paper_code', 'like', "%{$search}%")
                  ->orWhere('subject_name', 'like', "%{$search}%")
                  ->orWhere('exam_name', 'like', "%{$search}%");
            });
        }

        if ($request->filled('course_id')) {
            $query->where('course_id', $request->course_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('paper_set')) {
            $query->where('paper_set', $request->paper_set);
        }

        $papers = $query->paginate(15)->appends($request->all());

        $courses = Course::where('status', 1)->orderBy('course_title', 'asc')->get();

        $stats = [
            'total'     => LmsQuestionPaper::count(),
            'published' => LmsQuestionPaper::where('status', 'published')->count(),
            'approved'  => LmsQuestionPaper::where('status', 'approved')->count(),
            'draft'     => LmsQuestionPaper::where('status', 'draft')->count(),
        ];

        return view('backend.theme.clasic.lms.question_papers.index', compact('papers', 'courses', 'stats'));
    }

    /**
     * Store new Question Paper & redirect to builder studio
     */
    public function store(Request $request)
    {
        $request->validate([
            'title'            => 'required|string|max:191',
            'course_id'        => 'nullable|exists:courses,id',
            'class_level'      => 'nullable|string|max:60',
            'exam_name'        => 'required|string|max:150',
            'subject_name'     => 'required|string|max:150',
            'subject_code'     => 'required|string|max:20',
            'academic_year'    => 'required|string|max:20',
            'duration_minutes' => 'required|integer|min:5|max:360',
            'total_marks'      => 'required|numeric|min:1',
            'pass_marks'       => 'nullable|numeric|min:0',
            'paper_set'        => 'nullable|string|max:20',
            'layout_type'      => 'nullable|string|max:40',
        ]);

        DB::beginTransaction();
        try {
            $paperCode = LmsQuestionPaper::generatePaperCode($request->subject_code, $request->academic_year);

            $paper = LmsQuestionPaper::create([
                'paper_code'       => $paperCode,
                'title'            => $request->title,
                'course_id'        => $request->course_id,
                'class_level'      => $request->input('class_level', 'Class 9-10'),
                'institution_name' => $request->input('institution_name', 'Wake Up ICT Academy & Laboratory'),
                'board_name'       => $request->input('board_name', 'Wake Up ICT Technical & Educational Board'),
                'exam_name'        => $request->exam_name,
                'subject_name'     => $request->subject_name,
                'subject_code'     => $request->subject_code,
                'academic_year'    => $request->academic_year,
                'duration_minutes' => (int)$request->duration_minutes,
                'total_marks'      => (float)$request->total_marks,
                'pass_marks'       => (float)($request->pass_marks ?: 40.0),
                'negative_marks'   => (float)$request->input('negative_marks', 0.0),
                'instructions'     => $request->input('instructions', "১. প্রতিটি প্রশ্নের মান সমান।\n২. সকল প্রশ্নের উত্তর দেওয়া আবশ্যক।\n৩. বলপয়েন্ট কলম দিয়ে বৃত্ত ভরাট করুন।"),
                'status'           => 'draft',
                'layout_type'      => $request->input('layout_type', 'standard_board'),
                'paper_set'        => $request->input('paper_set', 'Set A'),
                'version'          => 1,
                'created_by'       => auth()->id(),
            ]);

            // Create initial default Section A: MCQ
            LmsQuestionPaperSection::create([
                'paper_id'           => $paper->id,
                'title'              => 'Section A: Multiple Choice Questions (বহুনির্বাচনি অভীক্ষা)',
                'instructions'       => 'সবগুলো প্রশ্নের উত্তর দাও। প্রতিটি প্রশ্নের মান ১।',
                'section_code'       => 'A',
                'order_index'        => 1,
                'marks_per_question' => 1.00,
                'total_marks'        => 0.00,
            ]);

            DB::commit();

            return redirect()->route('admin.question-papers.builder', $paper->id)
                ->with('success', "প্রশ্নপত্র '{$paper->title}' তৈরি হয়েছে! এখন ড্র্যাগ-অ্যান্ড-ড্রপ করে প্রশ্ন সাজান।");
        } catch (Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['error' => 'প্রশ্নপত্র তৈরিতে ত্রুটি: ' . $e->getMessage()]);
        }
    }

    /**
     * Visual Drag-and-Drop Question Paper Builder Studio
     */
    public function builder(Request $request, $id)
    {
        $paper = LmsQuestionPaper::with([
            'course',
            'sections.items.masterQuestion.options',
            'items.masterQuestion.options'
        ])->find($id);

        if (!$paper) {
            // Check if $id is actually a Quiz ID (e.g. user entered quiz ID into builder URL)
            $quiz = LmsQuiz::find($id);
            if ($quiz) {
                return redirect()->route('admin.quizzes.builder', $quiz->id);
            }
            abort(404, 'প্রশ্নপত্র বা কুইজ পাওয়া যায়নি।');
        }

        // Auto-link quiz if linked_quiz_id is present or if a quiz has this paper_id
        $linkedQuiz = $paper->linkedQuiz ?: LmsQuiz::where('paper_id', $paper->id)->first();
        if ($linkedQuiz && !$paper->linked_quiz_id) {
            $paper->update(['linked_quiz_id' => $linkedQuiz->id]);
        }

        // Ensure default section exists
        if ($paper->sections->isEmpty()) {
            $secTitle = $linkedQuiz ? 'কুইজের প্রশ্নাবলি (Quiz Questions)' : 'Section A: Multiple Choice Questions (বহুনির্বাচনি অভীক্ষা)';
            LmsQuestionPaperSection::create([
                'paper_id'           => $paper->id,
                'title'              => $secTitle,
                'instructions'       => 'সকল প্রশ্নের উত্তর দেওয়া আবশ্যক।',
                'section_code'       => 'A',
                'order_index'        => 1,
                'marks_per_question' => 1.00,
                'total_marks'        => 0.00,
            ]);
            $paper->load('sections');
        }

        // If paper canvas currently has 0 items, but linked quiz has questions: automatically import them!
        if ($paper->items->isEmpty() && $linkedQuiz && $linkedQuiz->questions()->count() > 0) {
            $section = $paper->sections->first();
            $existingQuestions = $linkedQuiz->questions()->with('options')->orderBy('order_index', 'asc')->get();
            $itemOrder = 0;
            foreach ($existingQuestions as $eq) {
                $itemOrder++;
                $masterId = $eq->parent_question_id;
                if (!$masterId || !LmsQuestion::where('id', $masterId)->exists()) {
                    $masterId = $eq->id;
                }

                $item = LmsQuestionPaperItem::create([
                    'paper_id'       => $paper->id,
                    'section_id'     => $section ? $section->id : null,
                    'question_id'    => $masterId,
                    'order_index'    => $itemOrder,
                    'marks'          => $eq->marks ?: 1.0,
                    'negative_marks' => $eq->negative_marks ?: 0.0,
                ]);
                $item->freezeSnapshot();
            }
            $paper->recalculateTotals();
            $paper->load([
                'sections.items.masterQuestion.options',
                'items.masterQuestion.options'
            ]);
        }

        // Fetch question library for left panel:
        // By default, load ALL active questions across all courses so admin sees the full question library first
        $qQuery = LmsQuestion::with('options')->where('is_archived', false);

        // Filter: Specific Quiz if selected
        $selectedQuizId = $request->input('library_quiz', $request->input('quiz_id'));
        if (!empty($selectedQuizId)) {
            if ($selectedQuizId === 'bank') {
                $qQuery->where(function ($q) {
                    $q->whereNull('quiz_id')->orWhere('quiz_id', 0);
                });
            } else {
                $qQuery->where('quiz_id', $selectedQuizId);
            }
        }

        // Filter: Course (Show ALL courses by default; only filter when explicitly chosen in the dropdown)
        $selectedCourseId = $request->input('library_course', $request->input('course_id'));
        if (!empty($selectedCourseId) && $selectedCourseId !== 'all') {
            $qQuery->where('course_id', $selectedCourseId);
        } else {
            $selectedCourseId = '';
        }

        if ($request->filled('library_search')) {
            $s = trim($request->library_search);
            $qQuery->where(function ($q) use ($s) {
                $q->where('question_text', 'like', "%{$s}%")
                  ->orWhere('category', 'like', "%{$s}%")
                  ->orWhere('chapter', 'like', "%{$s}%");
            });
        }

        if ($request->filled('library_category')) {
            $qQuery->where('category', $request->library_category);
        }

        if ($request->filled('library_chapter')) {
            $qQuery->where('chapter', $request->library_chapter);
        }

        if ($request->filled('library_type')) {
            $qQuery->where('question_type', $request->library_type);
        }

        if ($request->filled('library_difficulty')) {
            $qQuery->where('difficulty', $request->library_difficulty);
        }

        $libraryQuestions = $qQuery->latest('id')->paginate(30)->appends($request->all());

        // Category & chapter lists for filters and auto-pick
        $libraryBase = LmsQuestion::where('is_archived', false);

        $categories = (clone $libraryBase)->whereNotNull('category')->where('category', '!=', '')->distinct()->pluck('category')->sort()->values();
        $chapterCounts = (clone $libraryBase)->whereNotNull('chapter')
            ->where('chapter', '!=', '')
            ->select('chapter', DB::raw('count(*) as total'))
            ->groupBy('chapter')
            ->orderBy('total', 'desc')
            ->orderBy('chapter', 'asc')
            ->pluck('total', 'chapter');
        $chapters = $chapterCounts->keys()->values();
        $courseCounts = (clone $libraryBase)
            ->select('course_id', DB::raw('count(*) as q_count'))
            ->groupBy('course_id')
            ->pluck('q_count', 'course_id')
            ->toArray();

        $courses = Course::where('status', 1)->orderBy('course_title')->get()->map(function ($c) use ($courseCounts) {
            $c->q_count = $courseCounts[$c->id] ?? 0;
            return $c;
        });

        // Fetch active quizzes list for Quiz Filter dropdown in left panel
        $quizzes = LmsQuiz::withCount('questions')->orderBy('id', 'desc')->get();

        $totalQuestionsInLib = (clone $libraryBase)->count();

        // Calculate summary
        $totalQuestionsCount = $paper->items->count();
        $calculatedMarks = $paper->items->sum('marks');

        return view('backend.theme.clasic.lms.question_papers.builder', compact(
            'paper', 'libraryQuestions', 'categories', 'chapters', 'chapterCounts', 'courses', 'quizzes', 'selectedCourseId', 'selectedQuizId', 'totalQuestionsCount', 'calculatedMarks', 'totalQuestionsInLib'
        ));
    }

    /**
     * AJAX Save Draft / Drag-and-Drop State
     */
    public function saveDraft(Request $request, $id)
    {
        $paper = LmsQuestionPaper::findOrFail($id);
        $payload = $request->input('sections', []);

        DB::beginTransaction();
        try {
            $globalItemOrder = 0;

            foreach ($payload as $secIndex => $secData) {
                $secId = isset($secData['id']) ? $secData['id'] : null;
                $section = LmsQuestionPaperSection::where('paper_id', $paper->id)->where('id', $secId)->first();

                if ($section) {
                    $section->update([
                        'order_index' => $secIndex + 1,
                        'title'       => isset($secData['title']) ? $secData['title'] : $section->title,
                    ]);
                }

                $items = isset($secData['items']) && is_array($secData['items']) ? $secData['items'] : [];
                foreach ($items as $itemIndex => $itemData) {
                    $globalItemOrder++;
                    $itemId = isset($itemData['id']) ? $itemData['id'] : null;
                    $item = LmsQuestionPaperItem::where('paper_id', $paper->id)->where('id', $itemId)->first();

                    if ($item) {
                        $item->update([
                            'section_id'  => $section ? $section->id : null,
                            'order_index' => $globalItemOrder,
                            'marks'       => isset($itemData['marks']) && is_numeric($itemData['marks']) ? (float)$itemData['marks'] : $item->marks,
                        ]);
                    }
                }
            }

            $calculatedMarks = $paper->recalculateTotals();
            $this->syncPaperToLinkedQuiz($paper, true);

            DB::commit();

            return response()->json([
                'success'         => true,
                'message'         => 'প্রশ্নপত্রের ড্রাফট সফলভাবে সংরক্ষিত হয়েছে!',
                'total_marks'     => $calculatedMarks,
                'total_questions' => $paper->items()->count(),
                'updated_at'      => now()->toTimeString(),
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'সংরক্ষণ ব্যর্থ: ' . $e->getMessage()], 500);
        }
    }

    /**
     * AJAX Library Questions for Left Panel (Instant search & filter without page reload)
     */
    public function libraryQuestions(Request $request, $id)
    {
        try {
            $paper = LmsQuestionPaper::findOrFail($id);

            $qQuery = LmsQuestion::with('options')->where('is_archived', false);

            // Filter: Specific Quiz if selected
            $quizId = $request->input('quiz_id', $request->input('library_quiz'));
            if (!empty($quizId)) {
                if ($quizId === 'bank') {
                    $qQuery->where(function ($q) {
                        $q->whereNull('quiz_id')->orWhere('quiz_id', 0);
                    });
                } else {
                    $qQuery->where('quiz_id', $quizId);
                }
            }

            // Filter: Course (Show all courses by default unless explicitly chosen)
            $selectedCourseId = $request->input('course_id', $request->input('library_course'));
            if (!empty($selectedCourseId) && $selectedCourseId !== 'all') {
                $qQuery->where('course_id', $selectedCourseId);
            }

            if ($request->filled('search')) {
                $s = trim($request->search);
                $qQuery->where(function ($q) use ($s) {
                    $q->where('question_text', 'like', "%{$s}%")
                      ->orWhere('category', 'like', "%{$s}%")
                      ->orWhere('chapter', 'like', "%{$s}%");
                });
            }

            if ($request->filled('category')) {
                $qQuery->where('category', $request->category);
            }

            if ($request->filled('chapter')) {
                $qQuery->where('chapter', $request->chapter);
            }

            $typeParam = $request->input('type') ?: $request->input('question_type');
            if (!empty($typeParam)) {
                if ($typeParam === 'mcq') {
                    $qQuery->whereIn('question_type', ['mcq_single', 'mcq_multi', 'mcq']);
                } elseif ($typeParam === 'descriptive') {
                    $qQuery->whereIn('question_type', ['descriptive', 'translation']);
                } else {
                    $qQuery->where('question_type', $typeParam);
                }
            }

            if ($request->filled('difficulty')) {
                $qQuery->where('difficulty', $request->difficulty);
            }

            $page = max(1, (int)$request->input('page', 1));
            $perPage = 30;
            $total = (clone $qQuery)->count();
            $questions = $qQuery->latest('id')->skip(($page - 1) * $perPage)->take($perPage)->get();

            $mapped = $questions->map(function ($q) {
                return [
                    'id'            => $q->id,
                    'question_text' => $this->sanitizeUtf8($q->question_text),
                    'question_type' => $this->sanitizeUtf8($q->getTypeLabel()),
                    'marks'         => (float)$q->marks,
                    'marks_bn'      => LmsQuiz::toBengaliNumber($q->marks),
                    'difficulty'    => $this->sanitizeUtf8($q->difficulty),
                    'category'      => $this->sanitizeUtf8($q->category ?: 'General'),
                    'chapter'       => $this->sanitizeUtf8($q->chapter),
                    'stimulus'      => $this->sanitizeUtf8($q->stimulus),
                    'options_count' => $q->options->count(),
                ];
            });

            $jsonFlags = defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0;

            return response()->json([
                'success'   => true,
                'total'     => $total,
                'page'      => $page,
                'has_more'  => ($page * $perPage) < $total,
                'questions' => $mapped,
            ], 200, [], $jsonFlags);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'প্রশ্ন লোড করতে সমস্যা হয়েছে: ' . $this->sanitizeUtf8($e->getMessage()),
            ], 500);
        }
    }

    /**
     * Sanitize string to valid UTF-8 so JSON encoding never fails on malformed bytes.
     */
    protected function sanitizeUtf8($value)
    {
        if ($value === null || $value === '') {
            return $value;
        }
        $str = (string)$value;
        if (function_exists('mb_convert_encoding')) {
            $str = mb_convert_encoding($str, 'UTF-8', 'UTF-8');
        }
        if (function_exists('iconv')) {
            $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $str);
            if ($clean !== false) {
                $str = $clean;
            }
        }
        return $str;
    }

    /**
     * Add single Question into Paper Section (Zero Reload)
     */
    public function addItem(Request $request, $id)
    {
        $paper = LmsQuestionPaper::findOrFail($id);
        $questionId = $request->input('question_id');
        $sectionId = $request->input('section_id');

        $question = LmsQuestion::with('options')->findOrFail($questionId);

        // Check if section belongs to paper
        $section = LmsQuestionPaperSection::where('paper_id', $paper->id)->find($sectionId);
        if (!$section) {
            $section = $paper->sections()->first();
        }

        // Strictly block duplicate questions (by ID or normalized question text hash)
        $existingById = LmsQuestionPaperItem::where('paper_id', $paper->id)
            ->where('question_id', $questionId)
            ->exists();

        $targetHash = $question->question_hash ?: LmsQuestion::hashText($question->question_text);
        $existingByHash = false;
        if (!$existingById && $targetHash) {
            foreach ($paper->items()->with('masterQuestion')->get() as $pi) {
                $itemHash = ($pi->masterQuestion && $pi->masterQuestion->question_hash)
                    ? $pi->masterQuestion->question_hash
                    : LmsQuestion::hashText($pi->getQuestionText());
                if ($itemHash && $itemHash === $targetHash) {
                    $existingByHash = true;
                    break;
                }
            }
        }

        if ($existingById || $existingByHash) {
            return response()->json([
                'success' => false,
                'message' => 'এই প্রশ্নটি ইতিমধ্যে এই প্রশ্নপত্রে যুক্ত আছে। একই প্রশ্ন একাধিকবার যুক্ত করা যাবে না।'
            ], 422);
        }

        // Check if a related version from the same source concept is already in paper
        $rootId = $question->parent_question_id ?: $question->id;
        $relatedExists = LmsQuestionPaperItem::where('paper_id', $paper->id)
            ->where('question_id', '!=', $question->id)
            ->whereHas('masterQuestion', function($mq) use ($rootId) {
                $mq->where('id', $rootId)->orWhere('parent_question_id', $rootId);
            })->exists();

        $nextOrder = ($paper->items()->max('order_index') ?: 0) + 1;
        $marks = $request->filled('marks') ? (float)$request->marks : ($question->marks ?: 1.00);

        $item = LmsQuestionPaperItem::create([
            'paper_id'       => $paper->id,
            'section_id'     => $section ? $section->id : null,
            'question_id'    => $question->id,
            'order_index'    => $nextOrder,
            'marks'          => $marks,
            'negative_marks' => $question->negative_marks ?: 0.00,
        ]);

        $item->freezeSnapshot();
        $paper->recalculateTotals();

        $this->syncPaperToLinkedQuiz($paper, true);

        return response()->json([
            'success'         => true,
            'message'         => 'প্রশ্নটি প্রশ্নপত্রে সফলভাবে যোগ করা হয়েছে!',
            'item_id'         => $item->id,
            'section_id'      => $section ? $section->id : null,
            'total_marks'     => (float)$paper->total_marks,
            'total_marks_bn'  => LmsQuiz::toBengaliNumber($paper->total_marks),
            'total_questions' => $paper->items()->count(),
            'total_questions_bn' => LmsQuiz::toBengaliNumber($paper->items()->count()),
            'item' => [
                'id'            => $item->id,
                'question_id'   => $question->id,
                'question_text' => $question->question_text,
                'question_type' => $question->getTypeLabel(),
                'marks'         => (float)$item->marks,
                'stimulus'      => $question->stimulus,
                'correct_answer_text' => $question->correct_answer_text,
                'options'       => $question->options->map(function ($o, $idx) {
                    return [
                        'letter'     => LmsQuestion::getBengaliOptionLetter($idx),
                        'text'       => $o->option_text,
                        'is_correct' => (bool)$o->is_correct,
                    ];
                }),
            ]
        ]);
    }

    /**
     * Remove Item from Paper (Zero Reload)
     */
    public function removeItem($id, $itemId)
    {
        $paper = LmsQuestionPaper::findOrFail($id);
        $item = LmsQuestionPaperItem::where('paper_id', $paper->id)->findOrFail($itemId);
        $item->delete();

        $paper->recalculateTotals();

        $this->syncPaperToLinkedQuiz($paper, true);

        return response()->json([
            'success'         => true,
            'message'         => 'প্রশ্নটি অপসারিত হয়েছে!',
            'total_marks'     => (float)$paper->total_marks,
            'total_marks_bn'  => LmsQuiz::toBengaliNumber($paper->total_marks),
            'total_questions' => $paper->items()->count(),
            'total_questions_bn' => LmsQuiz::toBengaliNumber($paper->items()->count()),
        ]);
    }

    /**
     * Add Section to Paper (Zero Reload Supported)
     */
    public function addSection(Request $request, $id)
    {
        $paper = LmsQuestionPaper::findOrFail($id);

        // Normalize Bengali numerals in marks_per_question if entered (e.g. '১' => '1')
        if ($request->filled('marks_per_question')) {
            $bngToEng = ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9'];
            $request->merge([
                'marks_per_question' => strtr((string)$request->marks_per_question, $bngToEng)
            ]);
        }

        $request->validate([
            'title'              => 'required|string|max:150',
            'instructions'       => 'nullable|string',
            'section_code'       => 'required|string|max:100',
            'marks_per_question' => 'nullable|numeric|min:0.1',
        ]);

        $nextOrder = ($paper->sections()->max('order_index') ?: 0) + 1;

        $section = LmsQuestionPaperSection::create([
            'paper_id'           => $paper->id,
            'title'              => $request->title,
            'instructions'       => $request->instructions,
            'section_code'       => mb_strtoupper(trim((string)$request->section_code), 'UTF-8'),
            'order_index'        => $nextOrder,
            'marks_per_question' => $request->marks_per_question ? (float)$request->marks_per_question : 1.00,
            'total_marks'        => 0.00,
        ]);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "নতুন সেকশন '{$section->title}' তৈরি হয়েছে!",
                'section' => [
                    'id'           => $section->id,
                    'section_code' => $section->section_code,
                    'title'        => $section->title,
                    'instructions' => $section->instructions,
                    'order_index'  => $section->order_index,
                ]
            ], 200, [], JSON_UNESCAPED_UNICODE);
        }

        return redirect()->back()->with('success', "নতুন সেকশন '{$section->title}' তৈরি হয়েছে!");
    }

    /**
     * Delete Section (Zero Reload Supported)
     */
    public function deleteSection($id, $sectionId)
    {
        $paper = LmsQuestionPaper::findOrFail($id);
        $section = LmsQuestionPaperSection::where('paper_id', $paper->id)->findOrFail($sectionId);

        // Delete items in this section
        $section->items()->delete();
        $section->delete();

        $paper->recalculateTotals();

        $this->syncPaperToLinkedQuiz($paper, true);

        if (request()->ajax() || request()->wantsJson()) {
            return response()->json([
                'success'         => true,
                'message'         => 'সেকশন ও এর অন্তর্গত প্রশ্নসমূহ অপসারিত হয়েছে!',
                'total_marks'     => (float)$paper->total_marks,
                'total_marks_bn'  => LmsQuiz::toBengaliNumber($paper->total_marks),
                'total_questions' => $paper->items()->count(),
                'total_questions_bn' => LmsQuiz::toBengaliNumber($paper->items()->count()),
            ]);
        }

        return redirect()->back()->with('success', 'সেকশন ও এর অন্তর্গত প্রশ্নসমূহ অপসারিত হয়েছে!');
    }

    /**
     * Rule-Based / Random Auto Question Picker (Zero Reload Supported)
     */
    public function autoSelectQuestions(Request $request, $id)
    {
        $paper = LmsQuestionPaper::findOrFail($id);

        $request->validate([
            'section_id' => 'required|exists:lms_question_paper_sections,id',
            'count'      => 'required|integer|min:1|max:100',
        ]);

        $section = LmsQuestionPaperSection::where('paper_id', $paper->id)->findOrFail($request->section_id);

        $query = LmsQuestion::with('options')->where('is_archived', false);

        if ($request->filled('quiz_id')) {
            if ($request->quiz_id === 'bank') {
                $query->where(function ($q) {
                    $q->whereNull('quiz_id')->orWhere('quiz_id', 0);
                });
            } else {
                $query->where('quiz_id', $request->quiz_id);
            }
        }

        $selectedCourseId = $request->input('course_id');
        if (!empty($selectedCourseId) && $selectedCourseId !== 'all') {
            $query->where('course_id', $selectedCourseId);
        }

        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        if ($request->filled('chapter')) {
            $query->where('chapter', $request->chapter);
        }

        if ($request->filled('question_type')) {
            $type = $request->question_type;
            if ($type === 'mcq') {
                $query->whereIn('question_type', ['mcq_single', 'mcq_multi', 'mcq']);
            } elseif ($type === 'descriptive') {
                $query->whereIn('question_type', ['descriptive', 'translation']);
            } else {
                $query->where('question_type', $type);
            }
        }

        if ($request->filled('difficulty')) {
            $query->where('difficulty', $request->difficulty);
        }

        // Exclude questions already in this paper
        $existingQIds = $paper->items()->pluck('question_id')->filter()->toArray();
        if (!empty($existingQIds)) {
            $query->whereNotIn('id', $existingQIds);
        }

        $count = (int)$request->count;
        $matchedQuestions = $query->inRandomOrder()->limit(max($count * 3, 20))->get();

        if ($matchedQuestions->isEmpty()) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'নির্দিষ্ট ফিল্টারে কোনো নতুন উপযুক্ত প্রশ্ন পাওয়া যায়নি।'], 422);
            }
            return redirect()->back()->withErrors(['error' => 'নির্দিষ্ট ফিল্টারে কোনো নতুন উপযুক্ত প্রশ্ন পাওয়া যায়নি।']);
        }

        DB::beginTransaction();
        try {
            $currOrder = ($paper->items()->max('order_index') ?: 0);
            $added = 0;
            $addedList = [];

            $existingPaperHashes = [];
            foreach ($paper->items()->with('masterQuestion')->get() as $pi) {
                $h = ($pi->masterQuestion && $pi->masterQuestion->question_hash)
                    ? $pi->masterQuestion->question_hash
                    : \App\model\LmsQuestion::hashText($pi->getQuestionText());
                if ($h) {
                    $existingPaperHashes[$h] = true;
                }
            }

            foreach ($matchedQuestions as $q) {
                if ($added >= $count) {
                    break;
                }
                $h = $q->question_hash ?: \App\model\LmsQuestion::hashText($q->question_text);
                if ($h && isset($existingPaperHashes[$h])) {
                    continue;
                }
                if ($h) {
                    $existingPaperHashes[$h] = true;
                }
                $currOrder++;
                $marks = $section->marks_per_question ?: ($q->marks ?: 1.00);

                $item = LmsQuestionPaperItem::create([
                    'paper_id'       => $paper->id,
                    'section_id'     => $section->id,
                    'question_id'    => $q->id,
                    'order_index'    => $currOrder,
                    'marks'          => $marks,
                    'negative_marks' => $q->negative_marks ?: 0.00,
                ]);

                $item->freezeSnapshot();
                $added++;

                $addedList[] = [
                    'id'            => $item->id,
                    'question_id'   => $q->id,
                    'section_id'    => $section->id,
                    'question_text' => $q->question_text,
                    'question_type' => $q->getTypeLabel(),
                    'marks'         => (float)$item->marks,
                    'stimulus'      => $q->stimulus,
                    'options'       => $q->options->map(function ($o, $idx) {
                        return [
                            'letter'     => LmsQuestion::getBengaliOptionLetter($idx),
                            'text'       => $o->option_text,
                            'is_correct' => (bool)$o->is_correct,
                        ];
                    }),
                ];
            }

            $paper->recalculateTotals();

            $this->syncPaperToLinkedQuiz($paper, true);

            DB::commit();

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success'            => true,
                    'message'            => "স্বয়ংক্রিয়ভাবে {$added}টি প্রশ্ন '{$section->title}' সেকশনে যুক্ত হয়েছে!",
                    'added_count'        => $added,
                    'section_id'         => $section->id,
                    'items'              => $addedList,
                    'total_marks'        => (float)$paper->total_marks,
                    'total_marks_bn'     => LmsQuiz::toBengaliNumber($paper->total_marks),
                    'total_questions'    => $paper->items()->count(),
                    'total_questions_bn' => LmsQuiz::toBengaliNumber($paper->items()->count()),
                ]);
            }

            return redirect()->back()->with('success', "স্বয়ংক্রিয়ভাবে {$added}টি প্রশ্ন '{$section->title}' সেকশনে যুক্ত হয়েছে!");
        } catch (Exception $e) {
            DB::rollBack();
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'স্বয়ংক্রিয় প্রশ্ন বাছাই ব্যর্থ: ' . $e->getMessage()], 500);
            }
            return redirect()->back()->withErrors(['error' => 'স্বয়ংক্রিয় প্রশ্ন বাছাই ব্যর্থ: ' . $e->getMessage()]);
        }
    }

    /**
     * Offline Board Print Preview
     */
    public function printBoard($id)
    {
        $paper = LmsQuestionPaper::with([
            'sections.items.masterQuestion.options',
            'items.masterQuestion.options'
        ])->findOrFail($id);

        return view('backend.theme.clasic.lms.question_papers.print_board', compact('paper'));
    }

    /**
     * Teacher Answer Key & Marking Scheme View
     */
    public function teacherKey($id)
    {
        $paper = LmsQuestionPaper::with([
            'sections.items.masterQuestion.options',
            'items.masterQuestion.options'
        ])->findOrFail($id);

        return view('backend.theme.clasic.lms.question_papers.teacher_key', compact('paper'));
    }

    /**
     * Generate Variant Sets (Set A -> Set B, Set C, Set D)
     */
    public function generateVariantSets(Request $request, $id)
    {
        $paper = LmsQuestionPaper::with(['sections.items'])->findOrFail($id);
        $targetSet = $request->input('target_set', 'Set B');

        $exists = LmsQuestionPaper::where('master_paper_id', $paper->id)->where('paper_set', $targetSet)->first();
        if ($exists) {
            return redirect()->back()->withErrors(['error' => "{$targetSet} সেটটি ইতিমধ্যে বিদ্যমান আছে।"]);
        }

        DB::beginTransaction();
        try {
            $clonedCode = $paper->paper_code . '-' . str_replace(' ', '', $targetSet);

            $clonedPaper = $paper->replicate();
            $clonedPaper->paper_code = $clonedCode;
            $clonedPaper->title = $paper->title . " ({$targetSet})";
            $clonedPaper->paper_set = $targetSet;
            $clonedPaper->master_paper_id = $paper->id;
            $clonedPaper->status = 'draft';
            $clonedPaper->save();

            // Clone sections and shuffle questions within sections
            foreach ($paper->sections as $sec) {
                $clonedSec = $sec->replicate();
                $clonedSec->paper_id = $clonedPaper->id;
                $clonedSec->save();

                $items = $sec->items;
                $shuffledItems = $items->shuffle();

                $order = 0;
                foreach ($shuffledItems as $it) {
                    $order++;
                    $clonedIt = $it->replicate();
                    $clonedIt->paper_id = $clonedPaper->id;
                    $clonedIt->section_id = $clonedSec->id;
                    $clonedIt->order_index = $order;
                    $clonedIt->save();
                    $clonedIt->freezeSnapshot();
                }
            }

            $clonedPaper->recalculateTotals();

            DB::commit();

            return redirect()->route('admin.question-papers.builder', $clonedPaper->id)
                ->with('success', "সফলভাবে নতুন সেট '{$clonedPaper->title}' তৈরি হয়েছে!");
        } catch (Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['error' => 'সেট তৈরি ব্যর্থ: ' . $e->getMessage()]);
        }
    }

    /**
     * Publish Paper directly as an Online Exam in LMS Quizzes
     */
    public function publishOnline($id)
    {
        $paper = LmsQuestionPaper::with(['items.masterQuestion.options'])->findOrFail($id);

        if ($paper->items->isEmpty()) {
            return redirect()->back()->withErrors(['error' => 'প্রশ্নপত্রটি খালি। অনলাইন পরীক্ষায় প্রশ্ন সেট করতে প্রথমে ক্যানভাসে প্রশ্ন টেনে আনুন (Drag & Drop), "+" বাটনে চাপুন অথবা "অটো প্রশ্ন বাছাই" দিয়ে প্রশ্ন যোগ করুন।']);
        }

        DB::beginTransaction();
        try {
            // Find or create linked LmsQuiz
            $quiz = $paper->resolveLinkedQuiz() ?: new LmsQuiz();
            $quiz->paper_id              = $paper->id;
            $quiz->course_id             = $paper->course_id;
            $quiz->title                 = $paper->title;
            $quiz->description           = $paper->instructions;
            $quiz->quiz_type             = 'exam';
            $quiz->class_level           = $paper->class_level;
            $quiz->duration_minutes      = $paper->duration_minutes;
            $quiz->total_marks           = $paper->total_marks;
            $quiz->pass_marks            = $paper->pass_marks;
            $quiz->negative_marks        = $paper->negative_marks;
            $quiz->subject_code          = $paper->subject_code;
            $quiz->board_name            = $paper->board_name;
            $quiz->question_set          = $paper->paper_set;
            $quiz->is_published          = true;
            $quiz->save();

            $paper->update([
                'status'         => 'published',
                'linked_quiz_id' => $quiz->id,
            ]);

            // Synchronize all paper items into quiz questions so that student portal and upcoming exams show the exact questions!
            $quiz->syncQuestionsFromPaper();

            DB::commit();

            return redirect()->back()->with('success', "প্রশ্নপত্রটি সফলভাবে অনলাইন পরীক্ষা হিসেবে প্রকাশিত হয়েছে! কুইজ আইডি: #{$quiz->id}। শিক্ষার্থীরা এখন স্টুডেন্ট পোর্টাল থেকে এই পরীক্ষা দিতে পারবে (মোট প্রশ্ন: {$quiz->questions()->count()}টি)।");
        } catch (Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['error' => 'অনলাইন প্রকাশনা ব্যর্থ হয়েছে: ' . $e->getMessage()]);
        }
    }

    /**
     * Update Paper Settings
     */
    public function updateSettings(Request $request, $id)
    {
        $paper = LmsQuestionPaper::findOrFail($id);

        $request->validate([
            'title'            => 'required|string|max:191',
            'duration_minutes' => 'required|integer|min:5|max:360',
            'pass_marks'       => 'nullable|numeric|min:0',
            'negative_marks'   => 'nullable|numeric|min:0',
            'status'           => 'required|in:draft,review,approved,published,archived',
            'layout_type'      => 'nullable|string|max:40',
            'instructions'     => 'nullable|string',
        ]);

        $paper->update([
            'title'            => $request->title,
            'duration_minutes' => (int)$request->duration_minutes,
            'pass_marks'       => $request->filled('pass_marks') ? (float)$request->pass_marks : $paper->pass_marks,
            'negative_marks'   => (float)$request->input('negative_marks', 0.0),
            'status'           => $request->status,
            'layout_type'      => $request->input('layout_type', 'standard_board'),
            'instructions'     => $request->instructions,
        ]);

        // Synchronize updated settings to linked LmsQuiz (and Student Portal)
        $linkedQuiz = $paper->resolveLinkedQuiz();
        if ($linkedQuiz) {
            $needsQuestionSync = ($linkedQuiz->questions()->count() !== $paper->items()->count());
            $this->syncPaperToLinkedQuiz($paper, $needsQuestionSync);
        }

        return redirect()->back()->with('success', 'প্রশ্নপত্রের সেটিংস সফলভাবে হালনাগাদ করা হয়েছে!');
    }

    /**
     * Synchronize paper metadata (and optionally questions) to its linked LmsQuiz
     */
    protected function syncPaperToLinkedQuiz(LmsQuestionPaper $paper, bool $syncQuestions = false)
    {
        $quiz = $paper->resolveLinkedQuiz();
        if (!$quiz) {
            return;
        }

        if ($paper->linked_quiz_id !== $quiz->id) {
            $paper->update(['linked_quiz_id' => $quiz->id]);
        }

        $quizData = [
            'paper_id'         => $paper->id,
            'course_id'        => $paper->course_id ?: $quiz->course_id,
            'title'            => $paper->title,
            'description'      => $paper->instructions,
            'duration_minutes' => $paper->duration_minutes,
            'total_marks'      => $paper->total_marks,
            'pass_marks'       => $paper->pass_marks,
            'negative_marks'   => $paper->negative_marks,
            'question_set'     => $paper->paper_set ?: $quiz->question_set,
        ];

        if ($paper->status === 'published') {
            $quizData['is_published'] = true;
        } elseif (in_array($paper->status, ['draft', 'archived'])) {
            $quizData['is_published'] = false;
        }

        $quiz->update($quizData);

        if ($syncQuestions) {
            $quiz->syncQuestionsFromPaper();
        }
    }

    /**
     * Delete Question Paper
     */
    public function destroy($id)
    {
        $paper = LmsQuestionPaper::findOrFail($id);
        $paper->items()->delete();
        $paper->sections()->delete();
        $paper->delete();

        return redirect()->route('admin.question-papers.index')
            ->with('success', 'প্রশ্নপত্রটি সফলভাবে মুছে ফেলা হয়েছে!');
    }

    /**
     * Bulk Delete multiple Question Papers
     */
    public function bulkDelete(Request $request)
    {
        $ids = $request->input('paper_ids', []);
        if (is_string($ids)) {
            $ids = explode(',', $ids);
        }
        $ids = array_filter(array_map('intval', (array)$ids));

        if (empty($ids)) {
            return redirect()->route('admin.question-papers.index')
                ->with('error', 'মুছে ফেলার জন্য কোনো প্রশ্নপত্র নির্বাচিত করা হয়নি।');
        }

        $papers = LmsQuestionPaper::whereIn('id', $ids)->get();
        $deletedCount = 0;

        foreach ($papers as $paper) {
            \App\model\LmsQuiz::where('paper_id', $paper->id)->update(['paper_id' => null]);
            $paper->items()->delete();
            $paper->sections()->delete();
            $paper->delete();
            $deletedCount++;
        }

        return redirect()->route('admin.question-papers.index')
            ->with('success', "সফলভাবে {$deletedCount}টি প্রশ্নপত্র মুছে ফেলা হয়েছে।");
    }
}