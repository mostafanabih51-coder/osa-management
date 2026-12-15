import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';
import '../../core/theme/app_theme.dart';
import '../../services/api_service.dart';

class TeachersScreen extends StatefulWidget {
  const TeachersScreen({super.key});
  @override
  State<TeachersScreen> createState() => _TeachersScreenState();
}

class _TeachersScreenState extends State<TeachersScreen> {
  List<dynamic> teachers = [], students = [], supervisors = [];
  List<String> subjects = [];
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

  List<String> studentSubjects(dynamic student) {
    return list(student is Map ? student['subjects'] : null)
        .map((x) => x is Map ? '${x['subject'] ?? x['name'] ?? ''}' : '$x')
        .where((x) => x.trim().isNotEmpty)
        .toSet()
        .toList();
  }

  void msg(Object e) {
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text('$e'.replaceFirst('Exception: ', ''))),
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
    try { teachers = list(await ApiService.get('teachers')); } catch (e) { firstError ??= e; }
    try { students = list(await ApiService.get('students')); } catch (e) { firstError ??= e; }
    try {
      subjects = list(await ApiService.get('subjects'))
          .map((x) => x is Map ? '${x['subject'] ?? x['name'] ?? ''}' : '$x')
          .where((x) => x.trim().isNotEmpty).toSet().toList();
    } catch (e) { firstError ??= e; }
    if (subjects.isEmpty) subjects = List<String>.from(fallbackSubjects);
    try { supervisors = list(await ApiService.get('supervisors')); } catch (e) { firstError ??= e; }
    if (!mounted) return;
    setState(() {
      loading = false;
      loadError = teachers.isEmpty && firstError != null
          ? '$firstError'.replaceFirst('Exception: ', '')
          : null;
    });
  }

  Future<void> addOrEdit({Map<String, dynamic>? existing}) async {
    final name = TextEditingController(text: '${existing?['name'] ?? ''}');
    final phone = TextEditingController(text: '${existing?['phone'] ?? ''}');
    final email = TextEditingController(text: '${existing?['email'] ?? ''}');
    final specialization = TextEditingController(text: '${existing?['specialization'] ?? ''}');
    final key = GlobalKey<FormState>();
    final ok = await showDialog<bool>(
      context: context,
      builder: (d) => AlertDialog(
        title: Text(existing == null ? 'إضافة مدرس' : 'تعديل المدرس'),
        content: Form(
          key: key,
          child: SingleChildScrollView(
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              TextFormField(controller: name, decoration: const InputDecoration(labelText: 'الاسم *'), validator: (v) => v == null || v.trim().isEmpty ? 'مطلوب' : null),
              TextFormField(controller: phone, decoration: const InputDecoration(labelText: 'الهاتف')),
              TextFormField(controller: email, decoration: const InputDecoration(labelText: 'البريد'), keyboardType: TextInputType.emailAddress),
              TextFormField(controller: specialization, decoration: const InputDecoration(labelText: 'المادة / التخصص')),
            ]),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(d, false), child: const Text('إلغاء')),
          FilledButton(onPressed: () { if (key.currentState!.validate()) Navigator.pop(d, true); }, child: const Text('حفظ')),
        ],
      ),
    );
    if (ok == true) {
      try {
        final body = {
          'name': name.text.trim(), 'phone': phone.text.trim(), 'email': email.text.trim(),
          'specialization': specialization.text.trim(), 'status': 'active',
        };
        if (existing == null) {
          await ApiService.post('teachers', body);
        } else {
          await ApiService.put('teachers/${id(existing)}', body);
        }
        await load();
      } catch (e) { msg(e); }
    }
    for (final c in [name, phone, email, specialization]) c.dispose();
  }

  Future<void> remove(dynamic teacher) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (d) => AlertDialog(
        title: const Text('أرشفة المدرس'),
        content: Text('إيقاف ${teacher['name'] ?? ''}؟ ستظل جميع الحصص والروابط والمستحقات محفوظة.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(d, false), child: const Text('إلغاء')),
          FilledButton(onPressed: () => Navigator.pop(d, true), child: const Text('حذف')),
        ],
      ),
    );
    if (ok == true) {
      try { await ApiService.delete('teachers/${id(teacher)}'); await load(); } catch (e) { msg(e); }
    }
  }

  Future<void> assign(dynamic teacher, {bool reopenDetails = false}) async {
    if (students.isEmpty) {
      msg('لا يوجد طلاب محملون. افتح الطلاب وتأكد من اتصال التطبيق ثم أعد المحاولة.');
      return;
    }
    final available = students.where((s) => studentSubjects(s).isNotEmpty).toList();
    if (available.isEmpty) {
      msg('أضف مادة واحدة على الأقل للطالب قبل ربطه بالمدرس.');
      return;
    }

    int studentId = id(available.first);
    String subject = studentSubjects(available.first).first;
    int? supervisorId;
    final existingAssignment = (teacher['assignments'] is List ? List<dynamic>.from(teacher['assignments']) : <dynamic>[]).cast<dynamic>();
    final grossPrice = TextEditingController();
    final percentage = TextEditingController(text: '0');

    List<dynamic> candidates() => students.where((s) => studentSubjects(s).contains(subject)).toList();

    final ok = await showDialog<bool>(
      context: context,
      builder: (d) => StatefulBuilder(
        builder: (c, set) {
          final filtered = candidates();
          if (!filtered.any((s) => id(s) == studentId)) {
            studentId = filtered.isNotEmpty ? id(filtered.first) : 0;
          }
          final subjectOptions = subjects.where((s) => available.any((st) => studentSubjects(st).contains(s))).toList();
          return AlertDialog(
            title: Text('ربط طالب بمدرس: ${teacher['name'] ?? ''}'),
            content: SingleChildScrollView(
              child: Column(mainAxisSize: MainAxisSize.min, children: [
                DropdownButtonFormField<String>(
                  value: subjectOptions.contains(subject) ? subject : (subjectOptions.isNotEmpty ? subjectOptions.first : null),
                  items: subjectOptions.map((s) => DropdownMenuItem<String>(value: s, child: Text(s))).toList(),
                  onChanged: (v) {
                    if (v != null) set(() {
                      subject = v;
                      final f = candidates();
                      studentId = f.isEmpty ? 0 : id(f.first);
                    });
                  },
                  decoration: const InputDecoration(labelText: 'المادة المشترك بها الطالب'),
                ),
                const SizedBox(height: 8),
                DropdownButtonFormField<int>(
                  value: filtered.any((s) => id(s) == studentId) ? studentId : null,
                  items: filtered.map((s) => DropdownMenuItem<int>(value: id(s), child: Text('${s['name'] ?? ''}'))).toList(),
                  onChanged: (v) { if (v != null) set(() => studentId = v); },
                  decoration: const InputDecoration(labelText: 'الطالب'),
                ),
                const SizedBox(height: 14),
                const Align(alignment: Alignment.centerRight, child: Text('التوزيع المالي للحصة', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 15))),
                const SizedBox(height: 8),
                TextField(controller: grossPrice, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: const InputDecoration(labelText: 'سعر الحصة للطالب *'), onChanged: (_) => set(() {})),
                const SizedBox(height: 8),
                TextField(controller: percentage, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: const InputDecoration(labelText: 'نسبة الأكاديمية %'), onChanged: (_) => set(() {})),
                Builder(builder: (_) {
                  final gross = double.tryParse(grossPrice.text) ?? 0;
                  final pct = double.tryParse(percentage.text) ?? 0;
                  final net = gross * (1 - pct / 100);
                  final academy = gross - net;
                  Widget metric(String title, double value) => Expanded(child: Container(
                    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 12),
                    decoration: BoxDecoration(color: AppColors.surfaceDeep, borderRadius: BorderRadius.circular(12), border: Border.all(color: AppColors.border)),
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text(title, style: const TextStyle(color: AppColors.muted, fontSize: 12)),
                      const SizedBox(height: 5),
                      Text(value.toStringAsFixed(2), style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
                    ]),
                  ));
                  return Padding(padding: const EdgeInsets.only(top: 10), child: Row(children: [
                    metric('مستحق المدرس', net),
                    const SizedBox(width: 8),
                    metric('نصيب الأكاديمية', academy),
                  ]));
                }),
                DropdownButtonFormField<int?>(
                  value: supervisorId,
                  items: <DropdownMenuItem<int?>>[
                    const DropdownMenuItem<int?>(value: null, child: Text('بدون مشرف')),
                    ...supervisors.map((s) => DropdownMenuItem<int?>(value: id(s), child: Text('${s['name'] ?? ''}'))),
                  ],
                  onChanged: (v) => set(() => supervisorId = v),
                  decoration: const InputDecoration(labelText: 'المشرف (اختياري)'),
                ),
              ]),
            ),
            actions: [
              TextButton(onPressed: () => Navigator.pop(d, false), child: const Text('إلغاء')),
              FilledButton(
                onPressed: () {
                  final price = double.tryParse(grossPrice.text) ?? 0;
                  final pct = double.tryParse(percentage.text) ?? 0;
                  if (studentId > 0 && price > 0 && pct >= 0 && pct < 100) {
                    Navigator.pop(d, true);
                  } else {
                    msg('اختر طالبًا، وأدخل سعرًا أكبر من صفر ونسبة أكاديمية أقل من 100%.');
                  }
                },
                child: const Text('حفظ'),
              ),
            ],
          );
        },
      ),
    );

    if (ok == true) {
      try {
        final expectedPrice = double.parse(grossPrice.text);
        final expectedPercentage = double.tryParse(percentage.text) ?? 0;
        await ApiService.post('teacher-assignments', {
          'teacher_id': id(teacher), 'student_id': studentId, 'subject': subject,
          'lesson_price': expectedPrice,
          'academy_percentage': expectedPercentage,
          'supervisor_id': supervisorId, 'status': 'active',
        });

        // A successful HTTP response is not enough: confirm the relationship
        // by reading the teacher details endpoint again before showing success.
        final persistedResponse = await ApiService.get('teachers/${id(teacher)}');
        final persistedData = persistedResponse['data'] is Map
            ? persistedResponse['data'] as Map
            : persistedResponse;
        final persistedAssignments = list(persistedData['assignments']);
        final verified = persistedAssignments.any((assignment) {
          if (assignment is! Map || assignment['status'] != 'active') return false;
          final actualTeacher = int.tryParse('${assignment['teacher_id']}') ?? 0;
          final actualStudent = int.tryParse('${assignment['student_id']}') ?? 0;
          final actualPrice = double.tryParse('${assignment['lesson_price'] ?? ''}') ?? -1;
          final actualPercentage = double.tryParse('${assignment['academy_percentage'] ?? ''}') ?? -1;
          return actualTeacher == id(teacher) &&
              actualStudent == studentId &&
              '${assignment['subject'] ?? ''}' == subject &&
              (actualPrice - expectedPrice).abs() < 0.01 &&
              (actualPercentage - expectedPercentage).abs() < 0.01;
        });
        if (!verified) {
          throw StateError('لم يتم تأكيد حفظ ربط الطالب بالمدرس والمادة والسعر. لم نعرض العملية كنجاح.');
        }
        // Confirm the student is also present in the teacher's visible list.
        final visibleStudents = list(persistedData['students']);
        final visibleInTeacherPage = visibleStudents.any((student) {
          if (student is! Map || int.tryParse('${student['id']}') != studentId) return false;
          final pivot = student['pivot'];
          return pivot is Map &&
              '${pivot['subject'] ?? ''}' == subject &&
              ((double.tryParse('${pivot['lesson_price'] ?? ''}') ?? -1) - expectedPrice).abs() < 0.01;
        });
        if (!visibleInTeacherPage) {
          throw StateError('سجل الإسناد محفوظ، لكن الطالب غير ظاهر في قائمة طلاب المدرس. لم نعرض الربط كعملية مكتملة.');
        }
        await load();
        if (reopenDetails && mounted) {
          await details(id(teacher));
        }
        msg('تم حفظ الربط والتحقق من ظهور الطالب في قائمة المدرس.');
      } catch (e) { msg(e); }
    }
    grossPrice.dispose();
    percentage.dispose();
  }

  Future<void> unlinkAssignment(int assignmentId, int teacherId) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (d) => AlertDialog(
        title: const Text('فك ربط الطالب'),
        content: const Text('سيتم إنهاء ربط الطالب بهذه المادة مع الاحتفاظ بسجل الربط والحصص السابقة والمستحقات. لن يتم حذف الطالب. هل تريد المتابعة؟'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(d, false), child: const Text('إلغاء')),
          FilledButton(onPressed: () => Navigator.pop(d, true), child: const Text('فك الربط')),
        ],
      ),
    );
    if (ok != true) {
      if (mounted) details(teacherId);
      return;
    }
    try {
      await ApiService.delete('teacher-assignments/$assignmentId');
      await load();
      if (mounted) {
        msg('تم فك الربط مع الاحتفاظ بالسجلات والحصص والمستحقات السابقة.');
        details(teacherId);
      }
    } catch (e) {
      msg(e);
      if (mounted) details(teacherId);
    }
  }

  Future<void> details(int teacherId) async {
    try {
      final response = await ApiService.get('teachers/$teacherId');
      final data = response is Map && response['data'] is Map ? response['data'] : response;
      final teacher = data['teacher'] is Map ? Map<String, dynamic>.from(data['teacher']) : <String, dynamic>{};
      final assignments = list(data['assignments']);
      final activeAssignments = assignments.where((a) => a is Map && a['status'] == 'active').toList();
      final lessons = list(data['lessons']);
      final privateLessons = list(data['private_lessons']);
      final groupLessons = list(data['group_lessons']);
      List<dynamic> resources = [];
      try { resources = list(await ApiService.get('academic/resources?teacher_id=$teacherId')); } catch (_) {}
      if (!mounted) return;
      await showDialog<void>(
        context: context,
        builder: (d) => AlertDialog(
          title: Text('${teacher['name'] ?? 'المدرس'}'),
          content: SizedBox(
            width: 620,
            child: SingleChildScrollView(
              child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                Text('التخصص: ${teacher['specialization'] ?? '-'}'),
                Text('المستحق: ${data['due'] ?? 0} • المدفوع: ${data['paid'] ?? 0} • المتبقي: ${data['remaining'] ?? 0}'),
                FilledButton.icon(onPressed: () { Navigator.pop(d); assign(teacher, reopenDetails: true); }, icon: const Icon(Icons.link, color: AppColors.yellow), label: const Text('ربط طالب / مادة / سعر')),
                const Divider(),
                Text('الطلاب والمواد المرتبطة (${activeAssignments.length})', style: const TextStyle(fontWeight: FontWeight.bold)),
                if (activeAssignments.isEmpty) const Text('لا يوجد طلاب مرتبطون بهذا المدرس.'),
                ...activeAssignments.map((a) {
                  final student = a['student'] is Map ? a['student'] as Map : <String, dynamic>{};
                  return ListTile(
                    dense: true,
                    contentPadding: EdgeInsets.zero,
                    title: Text('${student['name'] ?? 'طالب'} • ${a['subject'] ?? ''}'),
                    subtitle: Text('سعر الطالب ${a['lesson_price'] ?? 0} • مستحق المدرس ${a['teacher_rate'] ?? 0} • نسبة الأكاديمية ${a['academy_percentage'] ?? 0}%'),
                    trailing: IconButton(
                      tooltip: 'فك ربط الطالب من هذه المادة',
                      icon: const Icon(Icons.link_off, color: AppColors.magenta),
                      onPressed: () {
                        final assignmentId = int.tryParse('${a['id']}') ?? 0;
                        Navigator.pop(d);
                        if (assignmentId > 0) unlinkAssignment(assignmentId, teacherId);
                      },
                    ),
                  );
                }),
                const Divider(),
                Text('Private (${privateLessons.length})', style: const TextStyle(fontWeight: FontWeight.bold)),
                if (privateLessons.isEmpty) const Text('لا توجد حصص Private.'),
                ...privateLessons.take(20).map((l) => Text('• ${l['student']?['name'] ?? 'طالب'} — ${l['subject'] ?? ''} — ${l['starts_at'] ?? ''}')),
                const Divider(),
                Text('Groups (${groupLessons.length})', style: const TextStyle(fontWeight: FontWeight.bold)),
                if (groupLessons.isEmpty) const Text('لا توجد حصص Groups.'),
                ...groupLessons.take(20).map((l) => Text('• ${l['group']?['name'] ?? 'مجموعة'} — ${l['subject'] ?? ''} — ${l['starts_at'] ?? ''}')),
                const Divider(),
                Text('كل الحصص (${lessons.length})', style: const TextStyle(fontWeight: FontWeight.bold)),
                if (lessons.isEmpty) const Text('لا توجد حصص مسجلة.'),
                ...lessons.take(20).map((l) => Text('• ${l['subject'] ?? ''} — ${l['starts_at'] ?? ''} — ${l['status'] ?? ''}')),
                const Divider(),
                Text('المرفقات (${resources.length})', style: const TextStyle(fontWeight: FontWeight.bold)),
                if (resources.isEmpty) const Text('لا توجد مرفقات.'),
                ...resources.map((r) => ListTile(
                  dense: true,
                  contentPadding: EdgeInsets.zero,
                  title: Text('${r['title'] ?? ''}'),
                  subtitle: Text('${r['type'] ?? ''} • ${r['description'] ?? ''}'),
                  trailing: r['url'] == null ? null : IconButton(
                    onPressed: () async {
                      final u = Uri.tryParse('${r['url']}');
                      if (u != null) await launchUrl(u, mode: LaunchMode.externalApplication);
                    },
                    icon: const Icon(Icons.open_in_new),
                  ),
                )),
                Text('العلاقات والأسعار: ${assignments.length}'),
              ]),
            ),
          ),
          actions: [TextButton(onPressed: () => Navigator.pop(d), child: const Text('إغلاق'))],
        ),
      );
    } catch (e) { msg(e); }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('المدرسون'), actions: [IconButton(onPressed: load, icon: const Icon(Icons.refresh))]),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => addOrEdit(), backgroundColor: AppColors.magenta,
        icon: const Icon(Icons.person_add), label: const Text('إضافة مدرس'),
      ),
      body: loading
          ? const Center(child: CircularProgressIndicator())
          : RefreshIndicator(
              onRefresh: load,
              child: loadError != null
                  ? ListView(children: [
                      const SizedBox(height: 160),
                      const Center(child: Padding(padding: EdgeInsets.all(24), child: Text('تعذر تحميل المدرسين. اضغط تحديث للمحاولة مرة أخرى.', textAlign: TextAlign.center))),
                      Center(child: FilledButton(onPressed: load, child: const Text('إعادة المحاولة'))),
                    ])
                  : ListView(
                      padding: const EdgeInsets.fromLTRB(16, 12, 16, 90),
                      children: [
                        GlassSurface(
                          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
                          radius: 20,
                          blur: 12,
                          borderColor: AppColors.border,
                          child: Row(children: [
                            Container(
                              width: 46,
                              height: 46,
                              decoration: BoxDecoration(
                                color: AppColors.surfaceDeep,
                                borderRadius: BorderRadius.circular(15),
                                border: Border.all(color: AppColors.magenta.withValues(alpha: 0.45)),
                              ),
                              child: const Icon(Icons.groups_rounded, color: AppColors.yellow),
                            ),
                            const SizedBox(width: 12),
                            Expanded(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                              const Text('إدارة المدرسين', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
                              const SizedBox(height: 4),
                              Text('المدرسون: ${teachers.length} • الطلاب المتاحون للربط: ${students.length}', style: const TextStyle(color: AppColors.muted, height: 1.35)),
                            ])),
                          ]),
                        ),
                        if (teachers.isEmpty) const Padding(padding: EdgeInsets.all(30), child: Center(child: Text('لا يوجد مدرسون بعد.'))),
                        ...teachers.map((teacher) => GlassSurface(padding: EdgeInsets.zero, radius: 20, blur: 12,
                          child: ListTile(
                            onTap: () => details(id(teacher)),
                            leading: const CircleAvatar(backgroundColor: AppColors.blueGray, foregroundColor: AppColors.yellow, child: Icon(Icons.school)),
                            title: Text('${teacher['name'] ?? ''}', style: const TextStyle(fontWeight: FontWeight.bold)),
                            subtitle: Text('المادة: ${teacher['specialization'] ?? '-'}\nالطلاب المرتبطون: ${teacher['students_count'] ?? 0}\n${teacher['phone'] ?? teacher['email'] ?? ''}'),
                            isThreeLine: true,
                            trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                              IconButton(onPressed: () => details(id(teacher)), tooltip: 'عرض الطلاب والتفاصيل', icon: const Icon(Icons.people_alt_outlined)),
                              IconButton(onPressed: () => assign(teacher, reopenDetails: true), tooltip: 'ربط طالب', icon: const Icon(Icons.link)),
                              IconButton(onPressed: () => addOrEdit(existing: Map<String, dynamic>.from(teacher)), icon: const Icon(Icons.edit)),
                              IconButton(onPressed: () => remove(teacher), tooltip: 'أرشفة المدرس', icon: const Icon(Icons.archive_outlined)),
                            ]),
                          ),
                        )),
                      ],
                    ),
            ),
    );
  }
}
