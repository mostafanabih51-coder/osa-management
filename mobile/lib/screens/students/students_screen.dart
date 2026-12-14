import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';
import '../../core/theme/app_theme.dart';
import '../../services/api_service.dart';

class StudentsScreen extends StatefulWidget {
  const StudentsScreen({super.key});
  @override
  State<StudentsScreen> createState() => _StudentsScreenState();
}

class _StudentsScreenState extends State<StudentsScreen> {
  List<dynamic> students = [];
  List<String> subjects = [];
  List<dynamic> teachers = [];
  List<dynamic> supervisors = [];
  String? teacherLoadError;
  bool loading = true;
  String? loadError;

  static const fallbackSubjects = <String>[
    'العربية', 'اللغة الإنجليزية', 'الرياضيات', 'العلوم', 'الدراسات الاجتماعية',
    'Math', 'Science', 'English', 'Arabic', 'German', 'French', 'Spanish', 'Quran',
    'Chemistry', 'Physics', 'Biology', 'History', 'Geography', 'Philosophy',
  ];

  List<dynamic> list(dynamic value) {
    if (value is List) return List<dynamic>.from(value);
    if (value is Map && value['data'] is List) return List<dynamic>.from(value['data']);
    if (value is Map && value['data'] is Map && value['data']['data'] is List) {
      return List<dynamic>.from(value['data']['data']);
    }
    return [];
  }

  int id(dynamic value) => int.tryParse('${value['id']}') ?? 0;

  String subjectName(dynamic value) {
    return value is Map ? '${value['subject'] ?? value['name'] ?? ''}' : '$value';
  }

  void msg(Object error) {
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text('$error'.replaceFirst('Exception: ', ''))),
    );
  }

  @override
  void initState() {
    super.initState();
    load();
  }

  Future<void> load() async {
    if (mounted) setState(() { loading = true; loadError = null; });
    Object? firstError;
    try {
      students = list(await ApiService.get('students'));
    } catch (e) {
      firstError = e;
    }
    try {
      subjects = list(await ApiService.get('subjects'))
          .map(subjectName)
          .where((x) => x.trim().isNotEmpty)
          .toSet()
          .toList();
    } catch (e) {
      firstError ??= e;
    }
    List<dynamic> loadedTeachers = [];
    String? loadedTeacherError;
    try {
      loadedTeachers = list(await ApiService.get('teachers'));
    } catch (e) {
      loadedTeacherError = '$e'.replaceFirst('Exception: ', '');
      firstError ??= e;
    }
    try { supervisors = list(await ApiService.get('supervisors')); } catch (e) { firstError ??= e; }
    if (subjects.isEmpty) subjects = List<String>.from(fallbackSubjects);
    if (!mounted) return;
    setState(() {
      teachers = loadedTeachers;
      teacherLoadError = loadedTeacherError;
      loading = false;
      loadError = students.isEmpty && firstError != null
          ? '$firstError'.replaceFirst('Exception: ', '')
          : null;
    });
  }

  Future<void> editForm({Map<String, dynamic>? existing}) async {
    final name = TextEditingController(text: '${existing?['name'] ?? ''}');
    final phone = TextEditingController(text: '${existing?['phone'] ?? ''}');
    final parent = TextEditingController(text: '${existing?['parent_name'] ?? ''}');
    final grade = TextEditingController(text: '${existing?['grade'] ?? ''}');
    String curriculum = '${existing?['curriculum'] ?? 'مصري'}';
    bool allowLessonsWithDebt = existing?['allow_lessons_with_debt'] != false;
    final selected = <String>{
      ...list(existing?['subjects'])
          .map(subjectName)
          .where((x) => x.trim().isNotEmpty),
    };
    final selectedTeacherBySubject = <String, int?>{};
    final lessonPriceBySubject = <String, String>{};
    final academyPercentageBySubject = <String, String>{};
    final supervisorBySubject = <String, int?>{};
    for (final assignment in list(existing?['teacher_assignments'])) {
      if (assignment is! Map || assignment['status'] != 'active') continue;
      final subject = '${assignment['subject'] ?? ''}';
      if (subject.isEmpty) continue;
      selectedTeacherBySubject[subject] = int.tryParse('${assignment['teacher_id']}');
      lessonPriceBySubject[subject] = '${assignment['lesson_price'] ?? ''}';
      academyPercentageBySubject[subject] = '${assignment['academy_percentage'] ?? '0'}';
      supervisorBySubject[subject] = assignment['supervisor_id'] == null
          ? null : int.tryParse('${assignment['supervisor_id']}');
    }
    final key = GlobalKey<FormState>();

    final ok = await showDialog<bool>(
      context: context,
      builder: (dialogContext) {
        return StatefulBuilder(
          builder: (context, setDialogState) {
            return AlertDialog(
              title: Text(existing == null ? 'إضافة طالب' : 'تعديل بيانات الطالب'),
              content: SizedBox(
                width: 520,
                child: SingleChildScrollView(
                  child: Form(
                    key: key,
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        TextFormField(
                          controller: name,
                          decoration: const InputDecoration(labelText: 'اسم الطالب *'),
                          validator: (v) => v == null || v.trim().isEmpty ? 'مطلوب' : null,
                        ),
                        TextFormField(
                          controller: phone,
                          decoration: const InputDecoration(labelText: 'هاتف الطالب'),
                        ),
                        TextFormField(
                          controller: parent,
                          decoration: const InputDecoration(labelText: 'اسم ولي الأمر'),
                        ),
                        TextFormField(
                          controller: grade,
                          decoration: const InputDecoration(labelText: 'الصف'),
                        ),
                        DropdownButtonFormField<String>(
                          value: const ['مصري','خليجي','International','لغات'].contains(curriculum) ? curriculum : 'مصري',
                          decoration: const InputDecoration(labelText: 'المنهج'),
                          items: const [
                            DropdownMenuItem(value: 'مصري', child: Text('مصري')),
                            DropdownMenuItem(value: 'خليجي', child: Text('خليجي')),
                            DropdownMenuItem(value: 'International', child: Text('International')),
                            DropdownMenuItem(value: 'لغات', child: Text('لغات')),
                          ],
                          onChanged: (v) { if (v != null) setDialogState(() => curriculum = v); },
                        ),
                        SwitchListTile(
                          contentPadding: EdgeInsets.zero,
                          value: allowLessonsWithDebt,
                          title: const Text('السماح باستمرار الحصص مع وجود مديونية'),
                          subtitle: const Text('عند الإيقاف، يمنع النظام جدولة حصة خاصة جديدة وتسجيل الحضور حتى سداد المديونية.'),
                          onChanged: (value) => setDialogState(() => allowLessonsWithDebt = value),
                        ),
                        const SizedBox(height: 12),
                        const Text(
                          'المواد المشترك بها',
                          style: TextStyle(fontWeight: FontWeight.bold),
                        ),
                        ...subjects.map(
                          (subject) => CheckboxListTile(
                            dense: true,
                            value: selected.contains(subject),
                            title: Text(subject),
                            onChanged: (value) {
                              setDialogState(() {
                                if (value == true) {
                                  selected.add(subject);
                                  academyPercentageBySubject.putIfAbsent(subject, () => '0');
                                } else {
                                  selected.remove(subject);
                                }
                              });
                            },
                          ),
                        ),
                        if (selected.isNotEmpty) ...[
                          const Divider(height: 24),
                          const Text('تحديد مدرس لكل مادة', style: TextStyle(fontWeight: FontWeight.bold)),
                          const SizedBox(height: 8),
                          if (teacherLoadError != null)
                            Text('تعذر تحميل قائمة المدرسين. تأكد من أن حسابك لديه صلاحية عرض المدرسين (view_teachers)، ثم أعد المحاولة.\n$teacherLoadError')
                          else if (teachers.isEmpty)
                            const Text('يمكنك تسجيل الطالب ومواده الآن، ثم تعيين المدرس لاحقًا.'),
                          ...selected.map((subject) {
                            final selectedTeacher = teachers.any((item) => id(item) == selectedTeacherBySubject[subject])
                                ? selectedTeacherBySubject[subject] : null;
                            final selectedSupervisor = supervisors.any((item) => id(item) == supervisorBySubject[subject])
                                ? supervisorBySubject[subject] : null;
                            return Card(
                              margin: const EdgeInsets.only(bottom: 10),
                              child: Padding(
                                padding: const EdgeInsets.all(12),
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.stretch,
                                  children: [
                                    Text(subject, style: const TextStyle(fontWeight: FontWeight.bold)),
                                    DropdownButtonFormField<int>(
                                      value: selectedTeacher,
                                      decoration: const InputDecoration(labelText: 'المدرس المسؤول (اختياري)'),
                                      items: teachers.map((item) => DropdownMenuItem<int>(
                                        value: id(item), child: Text('${item['name'] ?? ''}'),
                                      )).toList(),
                                      onChanged: (value) => setDialogState(() => selectedTeacherBySubject[subject] = value),
                                    ),
                                    TextFormField(
                                      key: ValueKey('lesson-price-$subject'),
                                      initialValue: lessonPriceBySubject[subject] ?? '',
                                      keyboardType: const TextInputType.numberWithOptions(decimal: true),
                                      decoration: const InputDecoration(labelText: 'سعر الحصة للطالب *'),
                                      onChanged: (value) => lessonPriceBySubject[subject] = value,
                                    ),
                                    TextFormField(
                                      key: ValueKey('academy-percent-$subject'),
                                      initialValue: academyPercentageBySubject[subject] ?? '0',
                                      keyboardType: const TextInputType.numberWithOptions(decimal: true),
                                      decoration: const InputDecoration(labelText: 'نسبة الأكاديمية %'),
                                      onChanged: (value) => academyPercentageBySubject[subject] = value,
                                    ),
                                    DropdownButtonFormField<int?>(
                                      value: selectedSupervisor,
                                      decoration: const InputDecoration(labelText: 'المشرف (اختياري)'),
                                      items: <DropdownMenuItem<int?>>[
                                        const DropdownMenuItem<int?>(value: null, child: Text('بدون مشرف')),
                                        ...supervisors.map((item) => DropdownMenuItem<int?>(
                                          value: id(item), child: Text('${item['name'] ?? ''}'),
                                        )),
                                      ],
                                      onChanged: (value) => setDialogState(() => supervisorBySubject[subject] = value),
                                    ),
                                  ],
                                ),
                              ),
                            );
                          }),
                        ],
                      ],
                    ),
                  ),
                ),
              ),
              actions: [
                TextButton(
                  onPressed: () => Navigator.pop(dialogContext, false),
                  child: const Text('إلغاء'),
                ),
                FilledButton(
                  onPressed: () {
                    if (!key.currentState!.validate()) return;
                    for (final subject in selected) {
                      final teacherId = selectedTeacherBySubject[subject];
                      if (teacherId == null) continue;
                      final price = double.tryParse(lessonPriceBySubject[subject] ?? '');
                      final percentage = double.tryParse(academyPercentageBySubject[subject] ?? '0');
                      if (price == null || price < 0 ||
                          percentage == null || percentage < 0 || percentage > 99.99) {
                        msg('أدخل سعر الحصة ونسبة أكاديمية صحيحة لمادة: $subject، أو اترك المدرس دون تحديد الآن.');
                        return;
                      }
                    }
                    Navigator.pop(dialogContext, true);
                  },
                  child: const Text('حفظ'),
                ),
              ],
            );
          },
        );
      },
    );

    if (ok == true) {
      try {
        final assignments = selected
            .where((subject) => selectedTeacherBySubject[subject] != null)
            .map((subject) => {
              'subject': subject,
              'teacher_id': selectedTeacherBySubject[subject],
              'lesson_price': double.parse(lessonPriceBySubject[subject]!),
              'academy_percentage': double.parse(academyPercentageBySubject[subject] ?? '0'),
              'supervisor_id': supervisorBySubject[subject],
            }).toList();
        final body = {
          'name': name.text.trim(),
          'phone': phone.text.trim(),
          'parent_name': parent.text.trim(),
          'grade': grade.text.trim(),
          'curriculum': curriculum,
          'status': 'active',
          'allow_lessons_with_debt': allowLessonsWithDebt,
          'subjects': selected.toList(),
          'assignments': assignments,
        };
        int studentId;
        if (existing == null) {
          final created = await ApiService.post('students', body);
          final createdData = created['data'] is Map ? created['data'] : <String, dynamic>{};
          studentId = id(createdData);
          if (studentId <= 0) {
            throw StateError('تم إرسال بيانات الطالب لكن الخادم لم يُرجع رقمًا صالحًا للتحقق من الحفظ.');
          }
        } else {
          studentId = id(existing);
          await ApiService.put('students/$studentId', body);
        }

        final persistedResponse = await ApiService.get('students/$studentId');
        final persistedData = persistedResponse['data'] is Map
            ? persistedResponse['data'] as Map
            : <String, dynamic>{};
        final persistedAssignments = list(persistedData['teacher_assignments']);
        for (final expected in assignments) {
          final expectedTeacher = int.tryParse('${expected['teacher_id']}') ?? 0;
          final expectedPrice = double.tryParse('${expected['lesson_price'].toString()}') ?? -1;
          final expectedPercentage = double.tryParse('${expected['academy_percentage'].toString()}') ?? -1;
          final found = persistedAssignments.any((actual) {
            if (actual is! Map || actual['status'] != 'active') return false;
            final actualTeacher = int.tryParse('${actual['teacher_id']}') ?? 0;
            final actualPrice = double.tryParse('${actual['lesson_price'] ?? ''}') ?? -2;
            final actualPercentage = double.tryParse('${actual['academy_percentage'] ?? ''}') ?? -2;
            return actualTeacher == expectedTeacher &&
                '${actual['subject'] ?? ''}' == expected['subject'] &&
                (actualPrice - expectedPrice).abs() < 0.01 &&
                (actualPercentage - expectedPercentage).abs() < 0.01;
          });
          if (!found) {
            throw StateError('لم يتم تأكيد حفظ ربط المدرس بمادة ${expected['subject']} والسعر. لم نعرض العملية كنجاح.');
          }

          // Verify against the exact students collection shown on teacher details.
          final teacherResponse = await ApiService.get('teachers/$expectedTeacher');
          final teacherData = teacherResponse['data'] is Map
              ? teacherResponse['data'] as Map
              : teacherResponse;
          final visibleStudents = list(teacherData['students']);
          final visibleInTeacherPage = visibleStudents.any((student) {
            if (student is! Map || id(student) != studentId) return false;
            final pivot = student['pivot'];
            return pivot is Map &&
                '${pivot['subject'] ?? ''}' == expected['subject'] &&
                ((double.tryParse('${pivot['lesson_price'] ?? ''}') ?? -1) - expectedPrice).abs() < 0.01;
          });
          if (!visibleInTeacherPage) {
            throw StateError('تم حفظ سجل الإسناد، لكن الطالب لم يظهر في قائمة طلاب المدرس. لم نعرض الربط كعملية مكتملة.');
          }
        }
        await load();
        if (mounted) msg('تم حفظ بيانات الطالب والتحقق من الإسنادات المحفوظة.');
      } catch (e) {
        msg(e);
      }
    }

    for (final controller in [name, phone, parent, grade]) {
      controller.dispose();
    }
  }

  Future<void> details(int studentId) async {
    try {
      final response = await ApiService.get('academic/students/$studentId');
      final data = response is Map && response['data'] is Map
          ? response['data']
          : response;
      final student = data['student'] is Map
          ? Map<String, dynamic>.from(data['student'])
          : <String, dynamic>{};
      final resources = list(data['resources']);
      final evaluations = list(data['evaluations']);
      final plans = list(data['plans']);

      if (!mounted) return;
      await showDialog<void>(
        context: context,
        builder: (dialogContext) {
          return AlertDialog(
            title: Text('${student['name'] ?? 'الطالب'}'),
            content: SizedBox(
              width: 620,
              child: SingleChildScrollView(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('المواد: ${list(student['subjects']).map(subjectName).join('، ')}'),
                    Text('المدرسون: ${list(student['teachers']).map((x) => x is Map ? '${x['name'] ?? ''}' : '').join('، ')}'),
                    Text('المجموعات: ${list(student['groups']).map((x) => x is Map ? '${x['name'] ?? ''}' : '').join('، ')}'),
                    Text('الحصص: ${list(student['lessons']).length} • الاشتراكات: ${list(student['subscriptions']).length} • المدفوعات: ${list(student['payments']).length}'),
                    const Divider(),
                    const Text('خطة الحصص الشهرية', style: TextStyle(fontWeight: FontWeight.bold)),
                    ...plans.map((p) => Text('• ${p['subject']}: ${p['completed_lessons'] ?? 0}/${p['monthly_lessons'] ?? 0}')),
                    const Divider(),
                    const Text('التقييمات', style: TextStyle(fontWeight: FontWeight.bold)),
                    ...evaluations.map((e) => Text('• ${e['title'] ?? 'تقييم'} — ${e['score'] ?? '-'}%')),
                    const Divider(),
                    const Text('الواجبات والامتحانات والروابط والمرفقات', style: TextStyle(fontWeight: FontWeight.bold)),
                    ...resources.map(
                      (resource) => ListTile(
                        dense: true,
                        contentPadding: EdgeInsets.zero,
                        title: Text('${resource['title'] ?? ''}'),
                        subtitle: Text('${resource['type'] ?? ''} • ${resource['description'] ?? ''}'),
                        trailing: resource['url'] == null
                            ? null
                            : IconButton(
                                onPressed: () async {
                                  final uri = Uri.tryParse('${resource['url']}');
                                  if (uri != null) {
                                    await launchUrl(uri, mode: LaunchMode.externalApplication);
                                  }
                                },
                                icon: const Icon(Icons.open_in_new),
                              ),
                      ),
                    ),
                  ],
                ),
              ),
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(dialogContext),
                child: const Text('إغلاق'),
              ),
            ],
          );
        },
      );
    } catch (e) {
      msg(e);
    }
  }

  Future<void> remove(Map<String, dynamic> student) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (dialogContext) {
        return AlertDialog(
          title: const Text('أرشفة الطالب'),
          content: Text('أرشفة ${student['name'] ?? ''}؟ ستظل بياناته ومواده وحصصه ومدفوعاته ومستحقاته محفوظة.'),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, false),
              child: const Text('إلغاء'),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(dialogContext, true),
              child: const Text('أرشفة'),
            ),
          ],
        );
      },
    );

    if (ok == true) {
      try {
        await ApiService.delete('students/${id(student)}');
        await load();
      } catch (e) {
        msg(e);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('الطلاب'),
        actions: [IconButton(onPressed: load, icon: const Icon(Icons.refresh))],
      ),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => editForm(),
        backgroundColor: AppColors.magenta,
        icon: const Icon(Icons.person_add),
        label: const Text('إضافة طالب'),
      ),
      body: loading
          ? const Center(child: CircularProgressIndicator())
          : RefreshIndicator(
              onRefresh: load,
              child: loadError != null
                  ? ListView(
                      children: [
                        const SizedBox(height: 160),
                        const Padding(
                          padding: EdgeInsets.all(24),
                          child: Text(
                            'تعذر تحميل الطلاب. اضغط إعادة المحاولة بدل عرض قائمة فارغة.',
                            textAlign: TextAlign.center,
                          ),
                        ),
                        Center(
                          child: FilledButton(
                            onPressed: load,
                            child: const Text('إعادة المحاولة'),
                          ),
                        ),
                      ],
                    )
                  : students.isEmpty
                      ? ListView(
                          children: const [
                            SizedBox(height: 180),
                            Center(child: Text('لا يوجد طلاب بعد.')),
                          ],
                        )
                      : ListView.builder(
                          padding: const EdgeInsets.fromLTRB(16, 12, 16, 90),
                          itemCount: students.length,
                          itemBuilder: (_, index) {
                            final student = Map<String, dynamic>.from(students[index]);
                            return GlassSurface(padding: EdgeInsets.zero, radius: 20, blur: 12,
                              child: ListTile(
                                onTap: () => details(id(student)),
                                leading: const CircleAvatar(backgroundColor: AppColors.blueGray, foregroundColor: AppColors.yellow, child: Icon(Icons.person)),
                                title: Text(
                                  '${student['name'] ?? ''}',
                                  style: const TextStyle(fontWeight: FontWeight.bold),
                                ),
                                subtitle: Text('${student['phone'] ?? ''}${student['status'] == 'inactive' ? ' • مؤرشف' : ''}'),
                                trailing: PopupMenuButton<String>(
                                  onSelected: (value) {
                                    if (value == 'details') details(id(student));
                                    if (value == 'edit') editForm(existing: student);
                                    if (value == 'delete') remove(student);
                                  },
                                  itemBuilder: (_) => const [
                                    PopupMenuItem(value: 'details', child: Text('التفاصيل')),
                                    PopupMenuItem(value: 'edit', child: Text('تعديل')),
                                    PopupMenuItem(value: 'delete', child: Text('أرشفة')),
                                  ],
                                ),
                              ),
                            );
                          },
                        ),
            ),
    );
  }
}
