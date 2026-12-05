<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\User;
use App\model\StudentAccount;
use App\model\LmsQuestion;
use App\model\LmsQuestionOption;
use App\model\LmsQuestionPaper;
use App\model\LmsQuestionPaperSection;
use App\model\LmsQuestionPaperItem;
use App\model\LmsQuiz;
use App\model\Course;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\UploadedFile;

class QuestionBookAndPaperBuilderTest extends TestCase
{
    protected $adminUser;
    protected $student;
    protected $course;
    protected $sampleQuestion;

    protected function setUp(): void
    {
        parent::setUp();

        // 1. Authenticated Admin User
        $this->adminUser = User::first() ?: User::create([
            'name'        => 'Paper Builder Admin',
            'email'       => 'admin_test_paper_' . rand(1000, 9999) . '@wakeupict.test',
            'password'    => Hash::make('password123'),
            'excess_type' => 'admin',
        ]);

        // 2. Student User
        $this->student = StudentAccount::create([
            'student_id_code' => StudentAccount::generateUniqueStudentId(),
            'name'     => 'Exam Student Test',
            'phone'    => '01711' . rand(100000, 999999),
            'email'    => 'student_paper_' . rand(1000, 9999) . '@wakeupict.test',
            'password' => Hash::make('secret123'),
            'status'   => 1,
        ]);

        // 3. Sample Course
        $this->course = Course::where('status', 1)->first() ?: Course::create([
            'course_title' => 'Advanced ICT & Programming',
            'course_slug'  => 'advanced-ict-' . rand(100, 999),
            'time_line'    => '3 Months',
            'price'        => 5000,
            'status'       => 1,
        ]);

        // 4. Sample Library Question
        $this->sampleQuestion = LmsQuestion::create([
            'course_id'     => $this->course->id,
            'question_text' => 'What is the full form of HTML in web technology?',
            'question_type' => 'mcq_single',
            'marks'         => 1.00,
            'negative_marks'=> 0.25,
            'category'      => 'Web Development',
            'chapter'       => 'Chapter 1: Internet & HTML',
            'topic'         => 'HTML Fundamentals',
            'difficulty'    => 'easy',
            'explanation'   => 'HTML stands for HyperText Markup Language.',
            'is_active'     => true,
            'is_archived'   => false,
        ]);

        LmsQuestionOption::create([
            'question_id' => $this->sampleQuestion->id,
            'option_text' => 'HyperText Markup Language',
            'is_correct'  => true,
            'order_index' => 1,
        ]);

        LmsQuestionOption::create([
            'question_id' => $this->sampleQuestion->id,
            'option_text' => 'HighText Machine Language',
            'is_correct'  => false,
            'order_index' => 2,
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->sampleQuestion) {
            $this->sampleQuestion->options()->delete();
            $this->sampleQuestion->delete();
        }

        if ($this->student) {
            $this->student->delete();
        }

        parent::tearDown();
    }

    /**
     * Test 1: Question Book Index and Filters
     */
    public function test_question_book_index_loads_with_filters()
    {
        $response = $this->actingAs($this->adminUser)
            ->get(route('admin.question-book.index', [
                'course_id'  => $this->course->id,
                'category'   => 'Web Development',
                'difficulty' => 'easy',
            ]));

        $response->assertStatus(200);
        $response->assertSee('ডিজিটাল প্রশ্ন বই ও প্রশ্ন লাইব্রেরি');
        $response->assertSee('What is the full form of HTML');
    }

    /**
     * Test 2: AJAX Question Preview
     */
    public function test_ajax_question_preview_returns_json()
    {
        $response = $this->actingAs($this->adminUser)
            ->get(route('admin.question-book.preview', $this->sampleQuestion->id));

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'question' => [
                'id'            => $this->sampleQuestion->id,
                'question_text' => 'What is the full form of HTML in web technology?',
                'category'      => 'Web Development',
            ]
        ]);
    }

    /**
     * Test 3: Question Creation & Duplication in Question Book
     */
    public function test_question_can_be_created_and_duplicated()
    {
        // Store
        $response = $this->actingAs($this->adminUser)
            ->post(route('admin.question-book.store'), [
                'question_text' => 'Which memory is non-volatile?',
                'question_type' => 'mcq_single',
                'marks'         => 1.0,
                'difficulty'    => 'medium',
                'course_id'     => $this->course->id,
                'options'       => ['ROM', 'RAM'],
                'correct_option'=> 0,
            ]);

        $response->assertSessionHas('success');
        $newQ = LmsQuestion::where('question_text', 'Which memory is non-volatile?')->first();
        $this->assertNotNull($newQ);
        $this->assertCount(2, $newQ->options);

        // Duplicate
        $dupResponse = $this->actingAs($this->adminUser)
            ->post(route('admin.question-book.duplicate', $newQ->id));

        $dupResponse->assertSessionHas('success');
        $this->assertDatabaseHas('lms_questions', [
            'question_text' => 'Which memory is non-volatile? (Copy)',
        ]);

        // Clean up
        LmsQuestionOption::where('question_id', $newQ->id)->delete();
        $newQ->delete();
        $dup = LmsQuestion::where('question_text', 'Which memory is non-volatile? (Copy)')->first();
        if ($dup) {
            $dup->options()->delete();
            $dup->delete();
        }
    }

    /**
     * Test 4: Question Paper Creation and Studio Access
     */
    public function test_question_paper_creation_and_builder_access()
    {
        $response = $this->actingAs($this->adminUser)
            ->post(route('admin.question-papers.store'), [
                'title'            => 'Final Exam ICT 2026',
                'course_id'        => $this->course->id,
                'exam_name'        => 'Annual Final Exam',
                'subject_name'     => 'Information Technology',
                'subject_code'     => '154',
                'academic_year'    => '2026',
                'duration_minutes' => 60,
                'total_marks'      => 50.0,
                'paper_set'        => 'Set A',
            ]);

        $paper = LmsQuestionPaper::where('title', 'Final Exam ICT 2026')->first();
        $this->assertNotNull($paper);
        $this->assertEquals('Set A', $paper->paper_set);

        // Verify default Section A was created
        $this->assertCount(1, $paper->sections);
        $this->assertEquals('A', $paper->sections->first()->section_code);

        // Access Builder Studio
        $builderResponse = $this->actingAs($this->adminUser)
            ->get(route('admin.question-papers.builder', $paper->id));

        $builderResponse->assertStatus(200);
        $builderResponse->assertSee('Final Exam ICT 2026');
        $builderResponse->assertSee('প্রশ্ন লাইব্রেরি');

        // Clean up
        $paper->sections()->delete();
        $paper->delete();
    }

    /**
     * Test 5: Add Question to Paper, Freeze Snapshot, and Save Draft
     */
    public function test_drag_and_drop_add_item_and_save_draft()
    {
        $paper = LmsQuestionPaper::create([
            'paper_code'       => 'QP-TEST-001',
            'title'            => 'Test Paper Snapshot',
            'course_id'        => $this->course->id,
            'exam_name'        => 'Term Exam',
            'subject_name'     => 'ICT',
            'subject_code'     => '154',
            'academic_year'    => '2026',
            'duration_minutes' => 45,
            'total_marks'      => 10.0,
            'status'           => 'draft',
            'paper_set'        => 'Set A',
        ]);

        $section = LmsQuestionPaperSection::create([
            'paper_id'     => $paper->id,
            'title'        => 'Section A: MCQ',
            'section_code' => 'A',
            'order_index'  => 1,
        ]);

        // Add Item
        $addResponse = $this->actingAs($this->adminUser)
            ->postJson(route('admin.question-papers.add-item', $paper->id), [
                'question_id' => $this->sampleQuestion->id,
                'section_id'  => $section->id,
                'marks'       => 2.0,
            ]);

        $addResponse->assertStatus(200);
        $addResponse->assertJson(['success' => true]);

        $item = LmsQuestionPaperItem::where('paper_id', $paper->id)->first();
        $this->assertNotNull($item);
        $this->assertEquals(2.0, $item->marks);

        // Verify Immutable Snapshot was saved
        $snapshot = $item->snapshot;
        $this->assertNotNull($snapshot);
        $this->assertEquals('What is the full form of HTML in web technology?', $snapshot['question_text']);
        $this->assertCount(2, $snapshot['options']);

        // Test saveDraft API
        $draftResponse = $this->actingAs($this->adminUser)
            ->postJson(route('admin.question-papers.save-draft', $paper->id), [
                'sections' => [
                    [
                        'id' => $section->id,
                        'items' => [
                            ['id' => $item->id, 'marks' => 3.5]
                        ]
                    ]
                ]
            ]);

        $draftResponse->assertStatus(200);
        $draftResponse->assertJson(['success' => true]);

        $item->refresh();
        $this->assertEquals(3.5, $item->marks);

        // Clean up
        $paper->items()->delete();
        $paper->sections()->delete();
        $paper->delete();
    }

    /**
     * Test 6: Board Print and Teacher Answer Key Views
     */
    public function test_board_print_and_teacher_answer_key_views()
    {
        $paper = LmsQuestionPaper::create([
            'paper_code'       => 'QP-TEST-PRINT',
            'title'            => 'Board Print Test Paper',
            'course_id'        => $this->course->id,
            'exam_name'        => 'Final Board Assessment',
            'subject_name'     => 'Information & Communication Technology',
            'subject_code'     => '154',
            'academic_year'    => '2026',
            'duration_minutes' => 60,
            'total_marks'      => 20.0,
            'status'           => 'approved',
            'paper_set'        => 'Set A',
        ]);

        $section = LmsQuestionPaperSection::create([
            'paper_id'     => $paper->id,
            'title'        => 'ক-বিভাগ: বহুনির্বাচনি অভীক্ষা',
            'section_code' => 'ক',
            'order_index'  => 1,
        ]);

        $item = LmsQuestionPaperItem::create([
            'paper_id'    => $paper->id,
            'section_id'  => $section->id,
            'question_id' => $this->sampleQuestion->id,
            'order_index' => 1,
            'marks'       => 1.0,
        ]);
        $item->freezeSnapshot();

        // 1. Board Print View
        $printResponse = $this->actingAs($this->adminUser)
            ->get(route('admin.question-papers.print-board', $paper->id));

        $printResponse->assertStatus(200);
        $printResponse->assertSee('Final Board Assessment');
        $printResponse->assertSee('ক-বিভাগ: বহুনির্বাচনি অভীক্ষা');
        $printResponse->assertSee('What is the full form of HTML');

        // 2. Teacher Answer Key View
        $keyResponse = $this->actingAs($this->adminUser)
            ->get(route('admin.question-papers.teacher-key', $paper->id));

        $keyResponse->assertStatus(200);
        $keyResponse->assertSee('শিক্ষক মূল্যায়ন নির্দেশিকা');
        $keyResponse->assertSee('HyperText Markup Language');
        $keyResponse->assertSee('HTML stands for HyperText Markup Language.');

        // Clean up
        $paper->items()->delete();
        $paper->sections()->delete();
        $paper->delete();
    }

    /**
     * Test 7: Variant Set Generation (Set A -> Set B)
     */
    public function test_variant_set_generation()
    {
        $paper = LmsQuestionPaper::create([
            'paper_code'       => 'QP-TEST-VARIANT',
            'title'            => 'Master Assessment',
            'course_id'        => $this->course->id,
            'exam_name'        => 'Term 1',
            'subject_name'     => 'ICT',
            'subject_code'     => '154',
            'academic_year'    => '2026',
            'duration_minutes' => 30,
            'total_marks'      => 10.0,
            'status'           => 'approved',
            'paper_set'        => 'Set A',
        ]);

        $section = LmsQuestionPaperSection::create([
            'paper_id'     => $paper->id,
            'title'        => 'Section A: MCQ',
            'section_code' => 'A',
            'order_index'  => 1,
        ]);

        $item = LmsQuestionPaperItem::create([
            'paper_id'    => $paper->id,
            'section_id'  => $section->id,
            'question_id' => $this->sampleQuestion->id,
            'order_index' => 1,
            'marks'       => 1.0,
        ]);
        $item->freezeSnapshot();

        // Clone to Set B
        $cloneResponse = $this->actingAs($this->adminUser)
            ->post(route('admin.question-papers.generate-variants', $paper->id), [
                'target_set' => 'Set B',
            ]);

        $cloneResponse->assertSessionHas('success');

        $clonedPaper = LmsQuestionPaper::where('master_paper_id', $paper->id)->where('paper_set', 'Set B')->first();
        $this->assertNotNull($clonedPaper);
        $this->assertEquals('Set B', $clonedPaper->paper_set);
        $this->assertCount(1, $clonedPaper->items);

        // Clean up
        $clonedPaper->items()->delete();
        $clonedPaper->sections()->delete();
        $clonedPaper->delete();

        $paper->items()->delete();
        $paper->sections()->delete();
        $paper->delete();
    }

    /**
     * Test 8: One-Click Publish to Online Quiz System
     */
    public function test_publish_paper_to_online_quiz_system()
    {
        $paper = LmsQuestionPaper::create([
            'paper_code'       => 'QP-TEST-ONLINE',
            'title'            => 'Annual Live Online Quiz 2026',
            'course_id'        => $this->course->id,
            'exam_name'        => 'Online Exam',
            'subject_name'     => 'ICT',
            'subject_code'     => '154',
            'academic_year'    => '2026',
            'duration_minutes' => 45,
            'total_marks'      => 20.0,
            'status'           => 'approved',
            'paper_set'        => 'Set A',
        ]);

        $section = LmsQuestionPaperSection::create([
            'paper_id'     => $paper->id,
            'title'        => 'Section A: MCQ',
            'section_code' => 'A',
            'order_index'  => 1,
        ]);

        $item = LmsQuestionPaperItem::create([
            'paper_id'    => $paper->id,
            'section_id'  => $section->id,
            'question_id' => $this->sampleQuestion->id,
            'order_index' => 1,
            'marks'       => 1.0,
        ]);
        $item->freezeSnapshot();

        // Publish Online
        $publishResponse = $this->actingAs($this->adminUser)
            ->post(route('admin.question-papers.publish-online', $paper->id));

        $publishResponse->assertSessionHas('success');

        $paper->refresh();
        $this->assertEquals('published', $paper->status);
        $this->assertNotNull($paper->linked_quiz_id);

        // Verify linked LmsQuiz was created and exists in database
        $linkedQuiz = LmsQuiz::find($paper->linked_quiz_id);
        $this->assertNotNull($linkedQuiz);
        $this->assertEquals('Annual Live Online Quiz 2026', $linkedQuiz->title);
        $this->assertTrue($linkedQuiz->is_published);

        // Clean up
        $linkedQuiz->delete();
        $paper->items()->delete();
        $paper->sections()->delete();
        $paper->delete();
    }

    /**
     * Test 9: Security - Unauthenticated User Redirected
     */
    public function test_unauthenticated_user_cannot_access_builder_or_teacher_key()
    {
        $paper = LmsQuestionPaper::create([
            'paper_code'       => 'QP-TEST-AUTH',
            'title'            => 'Confidential Exam',
            'exam_name'        => 'Board Exam',
            'subject_name'     => 'ICT',
            'subject_code'     => '154',
            'academic_year'    => '2026',
            'duration_minutes' => 60,
            'total_marks'      => 100.0,
            'status'           => 'draft',
        ]);

        $response = $this->get(route('admin.question-papers.teacher-key', $paper->id));
        $response->assertRedirect('/login');

        $builderResponse = $this->get(route('admin.question-papers.builder', $paper->id));
        $builderResponse->assertRedirect('/login');

        $paper->delete();
    }

    /**
     * Test 10: Admin can import MCQ questions into Question Book directly via CSV/Excel
     */
    public function test_admin_can_import_questions_into_question_book_via_csv()
    {
        $csvData = "question_text,option_a,option_b,option_c,option_d,correct_option,marks,explanation\n";
        $csvData .= "\"What does CSS stand for in web styling?\",\"Cascading Style Sheets\",\"Creative Style System\",\"Computer Styling Sheet\",\"Colorful Style Source\",\"A\",\"1.0\",\"CSS stands for Cascading Style Sheets.\"\n";
        $csvData .= "\"Which protocol is used to browse websites?\",\"FTP\",\"HTTP\",\"SMTP\",\"SSH\",\"B\",\"1.0\",\"HTTP is the protocol for web communication.\"\n";

        $tempPath = tempnam(sys_get_temp_dir(), 'qb_import_') . '.csv';
        file_put_contents($tempPath, $csvData);

        $uploadedFile = new UploadedFile(
            $tempPath,
            'qb_test_import.csv',
            'text/csv',
            null,
            true
        );

        $response = $this->actingAs($this->adminUser)
            ->post(route('admin.question-book.import'), [
                'import_mode'      => 'library',
                'course_id'        => $this->course->id,
                'default_category' => 'Web Development',
                'default_chapter'  => 'Chapter 2: CSS Basics',
                'excel_file'       => $uploadedFile,
            ]);

        $response->assertRedirect(route('admin.question-book.index'));
        $response->assertSessionHas('success');

        // Verify questions created in DB
        $q1 = LmsQuestion::where('question_text', 'What does CSS stand for in web styling?')->first();
        $this->assertNotNull($q1);
        $this->assertEquals($this->course->id, $q1->course_id);
        $this->assertEquals('Web Development', $q1->category);
        $this->assertEquals('Chapter 2: CSS Basics', $q1->chapter);
        $this->assertCount(4, $q1->options);
        $this->assertTrue((bool)$q1->options[0]->is_correct);

        $q2 = LmsQuestion::where('question_text', 'Which protocol is used to browse websites?')->first();
        $this->assertNotNull($q2);
        $this->assertEquals('HTTP', $q2->options[1]->option_text);
        $this->assertTrue((bool)$q2->options[1]->is_correct);

        // Clean up
        if ($q1) {
            $q1->options()->delete();
            $q1->delete();
        }
        if ($q2) {
            $q2->options()->delete();
            $q2->delete();
        }
    }

    /**
     * Test 11: Admin can import into a new quiz created directly from Question Book
     */
    public function test_admin_can_import_into_new_quiz_from_question_book()
    {
        $csvData = "question_text,option_a,option_b,option_c,option_d,correct_option,marks,explanation\n";
        $csvData .= "\"What is binary value of decimal 2?\",\"00\",\"10\",\"01\",\"11\",\"B\",\"2.0\",\"Decimal 2 equals 10 in binary.\"\n";

        $tempPath = tempnam(sys_get_temp_dir(), 'qb_newquiz_') . '.csv';
        file_put_contents($tempPath, $csvData);

        $uploadedFile = new UploadedFile(
            $tempPath,
            'qb_newquiz.csv',
            'text/csv',
            null,
            true
        );

        $response = $this->actingAs($this->adminUser)
            ->post(route('admin.question-book.import'), [
                'import_mode'      => 'new_quiz',
                'course_id'        => $this->course->id,
                'new_quiz_title'   => 'Imported Digital Number System Test',
                'quiz_type'        => 'exam',
                'duration_minutes' => 30,
                'excel_file'       => $uploadedFile,
            ]);

        $response->assertRedirect(route('admin.question-book.index'));
        $response->assertSessionHas('success');

        $quiz = LmsQuiz::where('title', 'Imported Digital Number System Test')->first();
        $this->assertNotNull($quiz);
        $this->assertEquals(2.0, $quiz->total_marks);

        $q = LmsQuestion::where('quiz_id', $quiz->id)->first();
        $this->assertNotNull($q);
        $this->assertEquals('What is binary value of decimal 2?', $q->question_text);

        // Clean up
        if ($q) {
            $q->options()->delete();
            $q->delete();
        }
        $quiz->delete();
    }

    /**
     * Test Auto-Pick Rule-Based Generator filtered by Question Type (e.g. fill_blanks)
     */
    public function test_auto_pick_questions_filtered_by_question_type()
    {
        $paper = LmsQuestionPaper::create([
            'paper_code'       => 'QP-AUTOPICK-' . uniqid(),
            'title'            => 'Auto-Pick Filter Test',
            'course_id'        => $this->course->id,
            'exam_name'        => 'Auto-Pick Test',
            'subject_name'     => 'ICT',
            'subject_code'     => '154',
            'academic_year'    => '2026',
            'duration_minutes' => 30,
            'total_marks'      => 10.0,
            'status'           => 'draft',
        ]);

        $section = LmsQuestionPaperSection::create([
            'paper_id'     => $paper->id,
            'title'        => 'Fill in the blanks Section',
            'section_code' => 'B',
            'order_index'  => 1,
        ]);

        // Create 2 Fill in the Blanks questions and 2 MCQ questions
        $fillBlankQ1 = LmsQuestion::create([
            'course_id'      => $this->course->id,
            'question_text'  => '৮ বিট সমান ______ বাইট।',
            'question_type'  => 'fill_blanks',
            'marks'          => 1.0,
            'difficulty'     => 'easy',
            'is_active'      => true,
        ]);
        $fillBlankQ2 = LmsQuestion::create([
            'course_id'      => $this->course->id,
            'question_text'  => 'কম্পিউটারের জনক হলেন ______।',
            'question_type'  => 'fill_blanks',
            'marks'          => 1.0,
            'difficulty'     => 'medium',
            'is_active'      => true,
        ]);
        $mcqQ1 = LmsQuestion::create([
            'course_id'      => $this->course->id,
            'question_text'  => 'র‍্যাম কোন ধরনের মেমরি?',
            'question_type'  => 'mcq_single',
            'marks'          => 1.0,
            'difficulty'     => 'easy',
            'is_active'      => true,
        ]);

        // Request auto-pick with question_type = 'fill_blanks'
        $response = $this->actingAs($this->adminUser)
            ->postJson(route('admin.question-papers.auto-select', $paper->id), [
                'section_id'    => $section->id,
                'question_type' => 'fill_blanks',
                'count'         => 2,
            ]);

        $response->assertJson([
            'success' => true,
        ]);

        $json = $response->json();
        $this->assertEquals(2, $json['added_count']);

        // Verify that only the fill_blanks questions were added
        $items = LmsQuestionPaperItem::where('paper_id', $paper->id)->where('section_id', $section->id)->get();
        $this->assertCount(2, $items);
        foreach ($items as $item) {
            $this->assertEquals('fill_blanks', $item->masterQuestion->question_type);
        }

        // Clean up
        $paper->items()->delete();
        $paper->sections()->delete();
        $paper->delete();

        $fillBlankQ1->delete();
        $fillBlankQ2->delete();
        $mcqQ1->delete();
    }

    /**
     * Test adding section with Bengali UTF-8 section_code and Bengali numerals in marks
     */
    public function test_admin_can_add_section_with_bengali_characters_and_numerals()
    {
        $paper = LmsQuestionPaper::create([
            'paper_code'    => 'QP-BN-TEST-' . rand(1000, 9999) . '-' . time(),
            'title'         => 'Bengali Section Test Paper',
            'course_id'     => $this->course->id,
            'total_marks'   => 10.00,
            'status'        => 'draft',
        ]);

        $response = $this->actingAs($this->adminUser)
            ->postJson(route('admin.question-papers.add-section', $paper->id), [
                'section_code'       => 'বহুনির্বাচনী (MCQ)',
                'title'              => 'সংক্ষিপ্ত প্রশ্ন',
                'marks_per_question' => '১.৫',
                'instructions'       => 'যেকোনো ১০টি প্রশ্নের উত্তর দাও',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
        ]);

        $json = $response->json();
        $this->assertTrue(mb_check_encoding($json['section']['section_code'], 'UTF-8'));
        $this->assertEquals('বহুনির্বাচনী (MCQ)', $json['section']['section_code']);

        $section = LmsQuestionPaperSection::where('paper_id', $paper->id)->first();
        $this->assertNotNull($section);
        $this->assertEquals('বহুনির্বাচনী (MCQ)', $section->section_code);
        $this->assertEquals(1.5, (float)$section->marks_per_question);

        // Clean up
        $paper->sections()->delete();
        $paper->delete();
    }

    /**
     * Test Admin can bulk delete multiple Question Papers with checkboxes
     */
    public function test_admin_can_bulk_delete_question_papers()
    {
        $paper1 = LmsQuestionPaper::create([
            'paper_code'    => 'QP-BULK-1-' . uniqid(),
            'title'         => 'Bulk Delete Test Paper 1',
            'status'        => 'draft',
            'academic_year' => '2026',
        ]);
        $paper2 = LmsQuestionPaper::create([
            'paper_code'    => 'QP-BULK-2-' . uniqid(),
            'title'         => 'Bulk Delete Test Paper 2',
            'status'        => 'draft',
            'academic_year' => '2026',
        ]);

        $response = $this->actingAs($this->adminUser)
            ->post(route('admin.question-papers.bulk-delete'), [
                'paper_ids' => [$paper1->id, $paper2->id],
            ]);

        $response->assertRedirect(route('admin.question-papers.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseMissing('lms_question_papers', ['id' => $paper1->id]);
        $this->assertDatabaseMissing('lms_question_papers', ['id' => $paper2->id]);
    }

    /**
     * Test Question Book and Student Practice count strictly reflect net master questions
     * and do NOT increase when an exam or quiz copies are created.
     */
    public function test_question_book_and_student_practice_count_remain_stable_when_exam_is_created()
    {
        // 1. Initial count in Question Book
        $initialRes = $this->actingAs($this->adminUser)->get(route('admin.question-book.index'));
        $initialStats = $initialRes->viewData('stats');
        $initialTotal = $initialStats['total'];
        $initialMcq = $initialStats['mcq'];

        // Initial count in student practice rotation
        $rotationService = app(\App\Services\PracticeQuestionRotationService::class);
        $initialStudentProgress = $rotationService->getStudentProgress($this->student->id);
        $initialStudentTotal = $initialStudentProgress['total_questions'];

        // 2. Create an exam / quiz with attached quiz-specific questions
        $quiz = LmsQuiz::create([
            'title'        => 'Test Exam for Count Isolation',
            'course_id'    => $this->course->id,
            'is_published' => true,
        ]);

        $quizQuestion = LmsQuestion::create([
            'quiz_id'       => $quiz->id,
            'question_text' => 'Cloned exam specific question for test isolate',
            'question_type' => 'mcq_single',
            'category'      => 'Web Development',
            'is_active'     => true,
            'is_archived'   => false,
        ]);

        LmsQuestionOption::create([
            'question_id' => $quizQuestion->id,
            'option_text' => 'Option A',
            'is_correct'  => true,
            'order_index' => 1,
        ]);
        LmsQuestionOption::create([
            'question_id' => $quizQuestion->id,
            'option_text' => 'Option B',
            'is_correct'  => false,
            'order_index' => 2,
        ]);

        // 3. Question Book count must remain exactly the same
        $afterRes = $this->actingAs($this->adminUser)->get(route('admin.question-book.index'));
        $afterStats = $afterRes->viewData('stats');
        $this->assertEquals($initialTotal, $afterStats['total'], 'Question Book total count must NOT increase when exam questions are created.');
        $this->assertEquals($initialMcq, $afterStats['mcq'], 'Question Book MCQ count must NOT increase when exam questions are created.');

        // Question Book questions list must not contain the exam copy
        $questionsInView = $afterRes->viewData('questions');
        $questionIds = $questionsInView->pluck('id')->toArray();
        $this->assertNotContains($quizQuestion->id, $questionIds, 'Question Book list must exclude quiz/exam copies.');

        // 4. Student Practice count must also remain strictly stable
        $afterStudentProgress = $rotationService->getStudentProgress($this->student->id);
        $this->assertEquals($initialStudentTotal, $afterStudentProgress['total_questions'], 'Student practice total MCQ count must NOT increase when exam questions are created.');

        // Cleanup
        $quizQuestion->options()->delete();
        $quizQuestion->delete();
        $quiz->delete();
    }

    /**
     * Test 13: Three-way synchronization between Paper Builder, Admin Quizzes, and Student Lobby
     */
    public function test_three_way_sync_between_paper_builder_admin_quizzes_and_student_lobby()
    {
        $paper = LmsQuestionPaper::create([
            'paper_code'       => 'QP-TEST-3WAY',
            'title'            => 'Initial Paper Title',
            'course_id'        => $this->course->id,
            'exam_name'        => 'Class Test',
            'subject_name'     => 'ICT',
            'subject_code'     => '154',
            'academic_year'    => '2026',
            'duration_minutes' => 20,
            'total_marks'      => 2.0,
            'pass_marks'       => 1.0,
            'status'           => 'draft',
            'paper_set'        => 'Set A',
        ]);

        $section = LmsQuestionPaperSection::create([
            'paper_id'     => $paper->id,
            'title'        => 'Section A',
            'section_code' => 'A',
            'order_index'  => 1,
        ]);

        $q2 = LmsQuestion::create([
            'question_text' => 'Second sync test question',
            'question_type' => 'mcq_single',
            'marks'         => 1.0,
            'is_active'     => true,
        ]);
        LmsQuestionOption::create(['question_id' => $q2->id, 'option_text' => 'Opt 1', 'is_correct' => true, 'order_index' => 1]);
        LmsQuestionOption::create(['question_id' => $q2->id, 'option_text' => 'Opt 2', 'is_correct' => false, 'order_index' => 2]);

        $item1 = LmsQuestionPaperItem::create([
            'paper_id'    => $paper->id,
            'section_id'  => $section->id,
            'question_id' => $this->sampleQuestion->id,
            'order_index' => 1,
            'marks'       => 1.0,
        ]);
        $item1->freezeSnapshot();

        $item2 = LmsQuestionPaperItem::create([
            'paper_id'    => $paper->id,
            'section_id'  => $section->id,
            'question_id' => $q2->id,
            'order_index' => 2,
            'marks'       => 1.0,
        ]);
        $item2->freezeSnapshot();

        // Publish online to create linked quiz
        $this->actingAs($this->adminUser)
            ->post(route('admin.question-papers.publish-online', $paper->id))
            ->assertSessionHas('success');

        $paper->refresh();
        $quiz = $paper->linkedQuiz;
        $this->assertNotNull($quiz);
        $this->assertEquals(2, $quiz->questions()->count());

        // 1. Update in Paper Builder -> syncs to Admin Quiz & Student Lobby
        $this->actingAs($this->adminUser)
            ->put(route('admin.question-papers.update-settings', $paper->id), [
                'title'            => 'Updated From Paper Builder',
                'duration_minutes' => 35,
                'pass_marks'       => 1.5,
                'negative_marks'   => 0.25,
                'status'           => 'published',
                'instructions'     => 'Paper builder instructions',
            ])
            ->assertSessionHas('success');

        $quiz->refresh();
        $this->assertEquals('Updated From Paper Builder', $quiz->title);
        $this->assertEquals(35, $quiz->duration_minutes);
        $this->assertEquals(1.5, (float)$quiz->pass_marks);
        $this->assertEquals('Paper builder instructions', $quiz->description);

        $lobbyRes = $this->actingAs($this->student, 'student')
            ->get(route('student.quiz.lobby', $quiz->id));
        $lobbyRes->assertStatus(200);
        $lobbyRes->assertSee('Updated From Paper Builder');
        $lobbyRes->assertSee('35 Mins');

        // 2. Update in Admin Quizzes -> syncs back to Paper Builder & Student Lobby
        $this->actingAs($this->adminUser)
            ->put(route('admin.quizzes.update', $quiz->id), [
                'course_id'        => $this->course->id,
                'title'            => 'Updated From Admin Quiz',
                'description'      => 'Quiz modal instructions',
                'quiz_type'        => 'exam',
                'duration_minutes' => 45,
                'pass_marks'       => 2.0,
                'negative_marks'   => 0,
                'question_set'     => 'Set A',
            ])
            ->assertSessionHas('success');

        $paper->refresh();
        $this->assertEquals('Updated From Admin Quiz', $paper->title);
        $this->assertEquals(45, $paper->duration_minutes);
        $this->assertEquals(2.0, (float)$paper->pass_marks);
        $this->assertEquals('Quiz modal instructions', $paper->instructions);

        $lobbyRes2 = $this->actingAs($this->student, 'student')
            ->get(route('student.quiz.lobby', $quiz->id));
        $lobbyRes2->assertStatus(200);
        $lobbyRes2->assertSee('Updated From Admin Quiz');
        $lobbyRes2->assertSee('45 Mins');

        // 3. Delete a question in Admin Quizzes -> removes item from Paper Builder too
        $quizQ = $quiz->questions()->first();
        $this->actingAs($this->adminUser)
            ->delete(route('admin.quizzes.delete-question', [$quiz->id, $quizQ->id]))
            ->assertSessionHas('success');

        $paper->refresh();
        $quiz->refresh();
        $this->assertEquals(1, $paper->items()->count());
        $this->assertEquals(1, $quiz->questions()->count());
        $this->assertEquals(1.0, (float)$paper->total_marks);
        $this->assertEquals(1.0, (float)$quiz->total_marks);

        // Cleanup
        foreach ($quiz->questions as $qq) {
            $qq->options()->delete();
            $qq->delete();
        }
        $quiz->delete();
        $paper->items()->delete();
        $paper->sections()->delete();
        $paper->delete();
        $q2->options()->delete();
        $q2->delete();
    }

    /**
     * Test 14: Snapshot fallback & lobby self-heal preserve exact question count (e.g. 30 instead of 29)
     */
    public function test_paper_snapshot_fallback_preserves_question_count_when_master_question_deleted()
    {
        $paper = LmsQuestionPaper::create([
            'paper_code'       => 'QP-TEST-SNAP',
            'title'            => 'Snapshot Count Test',
            'course_id'        => $this->course->id,
            'exam_name'        => 'Class Test',
            'subject_name'     => 'ICT',
            'subject_code'     => '154',
            'academic_year'    => '2026',
            'duration_minutes' => 20,
            'total_marks'      => 2.0,
            'pass_marks'       => 1.0,
            'status'           => 'draft',
            'paper_set'        => 'Set A',
        ]);

        $section = LmsQuestionPaperSection::create([
            'paper_id'     => $paper->id,
            'title'        => 'Section A',
            'section_code' => 'A',
            'order_index'  => 1,
        ]);

        $ephemeralQ = LmsQuestion::create([
            'question_text' => 'Ephemeral master question that gets deleted later',
            'question_type' => 'mcq_single',
            'marks'         => 1.0,
            'is_active'     => true,
        ]);
        LmsQuestionOption::create(['question_id' => $ephemeralQ->id, 'option_text' => 'Yes', 'is_correct' => true, 'order_index' => 1]);
        LmsQuestionOption::create(['question_id' => $ephemeralQ->id, 'option_text' => 'No', 'is_correct' => false, 'order_index' => 2]);

        $item1 = LmsQuestionPaperItem::create([
            'paper_id'    => $paper->id,
            'section_id'  => $section->id,
            'question_id' => $this->sampleQuestion->id,
            'order_index' => 1,
            'marks'       => 1.0,
        ]);
        $item1->freezeSnapshot();

        $item2 = LmsQuestionPaperItem::create([
            'paper_id'    => $paper->id,
            'section_id'  => $section->id,
            'question_id' => $ephemeralQ->id,
            'order_index' => 2,
            'marks'       => 1.0,
        ]);
        $item2->freezeSnapshot();

        $this->actingAs($this->adminUser)
            ->post(route('admin.question-papers.publish-online', $paper->id))
            ->assertSessionHas('success');

        $paper->refresh();
        $quiz = $paper->linkedQuiz;

        // Simulate master question deleted from Question Bank AND quiz having 1 missing question
        $ephemeralQ->options()->delete();
        $ephemeralQ->delete();
        $lastQuizQ = $quiz->questions()->orderBy('id', 'desc')->first();
        $lastQuizQ->options()->delete();
        $lastQuizQ->delete();

        $this->assertEquals(1, $quiz->questions()->count());

        // Visiting Student Lobby must self-heal and restore all 2 questions from snapshot
        $lobbyRes = $this->actingAs($this->student, 'student')
            ->get(route('student.quiz.lobby', $quiz->id));
        $lobbyRes->assertStatus(200);

        $quiz->refresh();
        $this->assertEquals(2, $quiz->getQuestionsCount());

        // Cleanup
        foreach ($quiz->questions as $qq) {
            $qq->options()->delete();
            $qq->delete();
        }
        $quiz->delete();
        $paper->items()->delete();
        $paper->sections()->delete();
        $paper->delete();
    }

    /**
     * Test 15: Paper-linked live exam attempt preserves all paper items without dropping similar/duplicate-hash items
     */
    public function test_paper_linked_exam_attempt_preserves_all_paper_items_in_take_quiz()
    {
        $paper = LmsQuestionPaper::create([
            'paper_code'       => 'QP-TEST-TAKE30',
            'title'            => 'Full Paper Attempt Count Test',
            'course_id'        => $this->course->id,
            'exam_name'        => 'Class Test',
            'subject_name'     => 'ICT',
            'subject_code'     => '154',
            'academic_year'    => '2026',
            'duration_minutes' => 20,
            'total_marks'      => 3.0,
            'pass_marks'       => 1.0,
            'status'           => 'draft',
            'paper_set'        => 'Set A',
        ]);

        $section = LmsQuestionPaperSection::create([
            'paper_id'     => $paper->id,
            'title'        => 'Section A',
            'section_code' => 'A',
            'order_index'  => 1,
        ]);

        $qSame1 = LmsQuestion::create([
            'question_text' => 'নিচের কোনটি সঠিক?',
            'question_type' => 'mcq_single',
            'marks'         => 1.0,
            'is_active'     => true,
        ]);
        LmsQuestionOption::create(['question_id' => $qSame1->id, 'option_text' => 'A1', 'is_correct' => true, 'order_index' => 1]);
        LmsQuestionOption::create(['question_id' => $qSame1->id, 'option_text' => 'B1', 'is_correct' => false, 'order_index' => 2]);

        $qSame2 = LmsQuestion::create([
            'question_text' => 'নিচের কোনটি সঠিক?',
            'question_type' => 'mcq_single',
            'marks'         => 1.0,
            'is_active'     => true,
        ]);
        LmsQuestionOption::create(['question_id' => $qSame2->id, 'option_text' => 'A2', 'is_correct' => true, 'order_index' => 1]);
        LmsQuestionOption::create(['question_id' => $qSame2->id, 'option_text' => 'B2', 'is_correct' => false, 'order_index' => 2]);

        foreach ([$this->sampleQuestion, $qSame1, $qSame2] as $idx => $qObj) {
            $item = LmsQuestionPaperItem::create([
                'paper_id'    => $paper->id,
                'section_id'  => $section->id,
                'question_id' => $qObj->id,
                'order_index' => $idx + 1,
                'marks'       => 1.0,
            ]);
            $item->freezeSnapshot();
        }

        $this->actingAs($this->adminUser)
            ->post(route('admin.question-papers.publish-online', $paper->id))
            ->assertSessionHas('success');

        $paper->refresh();
        $quiz = $paper->linkedQuiz;

        // Student starts the exam -> takeQuiz must show all 3 questions, not 2
        $startRes = $this->actingAs($this->student, 'student')
            ->post(route('student.quiz.start', $quiz->id));
        $startRes->assertRedirect();

        $attempt = \App\model\LmsQuizAttempt::where('quiz_id', $quiz->id)
            ->where('student_account_id', $this->student->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($attempt);
        $this->assertCount(3, $attempt->questions_snapshot);

        $takeRes = $this->actingAs($this->student, 'student')
            ->get(route('student.quiz.take', $attempt->id));
        $takeRes->assertStatus(200);
        $this->assertCount(3, $takeRes->viewData('questions'));

        // Cleanup
        $attempt->answers()->delete();
        $attempt->delete();
        foreach ($quiz->questions as $qq) {
            $qq->options()->delete();
            $qq->delete();
        }
        $quiz->delete();
        $paper->items()->delete();
        $paper->sections()->delete();
        $paper->delete();
        $qSame1->options()->delete();
        $qSame1->delete();
        $qSame2->options()->delete();
        $qSame2->delete();
    }

    /**
     * Test 16: Duplicate questions (same ID or same text) are strictly blocked in Paper Builder and Question Book assign
     */
    public function test_duplicate_questions_are_strictly_blocked_in_paper_builder_and_quiz_assign()
    {
        $paper = LmsQuestionPaper::create([
            'paper_code'       => 'QP-TEST-NODUP',
            'title'            => 'No Duplicate Test Paper',
            'course_id'        => $this->course->id,
            'exam_name'        => 'Class Test',
            'subject_name'     => 'ICT',
            'subject_code'     => '154',
            'academic_year'    => '2026',
            'duration_minutes' => 20,
            'total_marks'      => 1.0,
            'pass_marks'       => 1.0,
            'status'           => 'draft',
            'paper_set'        => 'Set A',
        ]);

        $section = LmsQuestionPaperSection::create([
            'paper_id'     => $paper->id,
            'title'        => 'Section A',
            'section_code' => 'A',
            'order_index'  => 1,
        ]);

        // 1. Add sampleQuestion once -> succeeds
        $this->actingAs($this->adminUser)
            ->postJson(route('admin.question-papers.add-item', $paper->id), [
                'question_id' => $this->sampleQuestion->id,
                'section_id'  => $section->id,
            ])
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        // 2. Try adding same question_id even with allow_duplicate=1 -> strictly blocked (422)
        $this->actingAs($this->adminUser)
            ->postJson(route('admin.question-papers.add-item', $paper->id), [
                'question_id'     => $this->sampleQuestion->id,
                'section_id'      => $section->id,
                'allow_duplicate' => 1,
            ])
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        // 3. Try adding a different question_id with identical question_text -> strictly blocked (422)
        $cloneSameText = LmsQuestion::create([
            'question_text' => $this->sampleQuestion->question_text,
            'question_type' => 'mcq_single',
            'marks'         => 1.0,
            'is_active'     => true,
        ]);

        $this->actingAs($this->adminUser)
            ->postJson(route('admin.question-papers.add-item', $paper->id), [
                'question_id' => $cloneSameText->id,
                'section_id'  => $section->id,
            ])
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->assertEquals(1, $paper->items()->count());

        // 4. QuestionBookController::assignToQuiz also blocks duplicates
        $quiz = LmsQuiz::create([
            'course_id'        => $this->course->id,
            'title'            => 'No Duplicate Assign Quiz',
            'quiz_type'        => 'exam',
            'duration_minutes' => 20,
            'total_marks'      => 0,
            'pass_marks'       => 1,
            'is_published'     => true,
        ]);

        $this->actingAs($this->adminUser)
            ->postJson(route('admin.question-book.assign-to-quiz'), [
                'question_id' => $this->sampleQuestion->id,
                'quiz_id'     => $quiz->id,
            ])
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->actingAs($this->adminUser)
            ->postJson(route('admin.question-book.assign-to-quiz'), [
                'question_id' => $this->sampleQuestion->id,
                'quiz_id'     => $quiz->id,
            ])
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->actingAs($this->adminUser)
            ->postJson(route('admin.question-book.assign-to-quiz'), [
                'question_id' => $cloneSameText->id,
                'quiz_id'     => $quiz->id,
            ])
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->assertEquals(1, $quiz->questions()->count());

        // Cleanup
        foreach ($quiz->questions as $qq) {
            $qq->options()->delete();
            $qq->delete();
        }
        $quiz->delete();
        $paper->items()->delete();
        $paper->sections()->delete();
        $paper->delete();
        $cloneSameText->delete();
    }

    /**
     * Test 17: Library questions AJAX endpoint handles malformed UTF-8 characters without breaking JSON
     */
    public function test_library_questions_handles_malformed_utf8_without_json_error()
    {
        $paper = LmsQuestionPaper::create([
            'paper_code'       => 'QP-TEST-UTF8',
            'title'            => 'UTF8 Library Filter Test',
            'course_id'        => $this->course->id,
            'exam_name'        => 'Class Test',
            'subject_name'     => 'ICT',
            'subject_code'     => '154',
            'academic_year'    => '2026',
            'duration_minutes' => 20,
            'total_marks'      => 1.0,
            'pass_marks'       => 1.0,
            'status'           => 'draft',
            'paper_set'        => 'Set A',
        ]);

        // Simulate a question with invalid UTF-8 bytes in chapter/text
        $badQuestion = LmsQuestion::create([
            'question_text' => "Database Management question \xB1\x31",
            'question_type' => 'mcq_single',
            'category'      => 'Database',
            'chapter'       => 'Database Management',
            'marks'         => 1.0,
            'is_active'     => true,
            'is_archived'   => false,
        ]);

        $res = $this->actingAs($this->adminUser)
            ->getJson(route('admin.question-papers.library-questions', [
                'id'      => $paper->id,
                'chapter' => 'Database Management',
            ]));

        $res->assertStatus(200)
            ->assertJson(['success' => true]);

        $badQuestion->delete();
        $paper->delete();
    }
}