import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../services/api_service.dart';

class FinanceScreen extends StatefulWidget {
  const FinanceScreen({super.key});
  @override
  State<FinanceScreen> createState() => _FinanceScreenState();
}

class _FinanceScreenState extends State<FinanceScreen> {
  Map<String, dynamic> summary = {};
  List<dynamic> teachers = [], supervisors = [], withdrawals = [], teacherDues = [], supervisorDues = [], bonuses = [], settings = [];
  bool loading = true;
  bool hasLoaded = false;
  List<String> loadErrors = [];

  List<dynamic> list(dynamic x) {
    if (x is List) return List<dynamic>.from(x);
    if (x is Map && x['data'] is List) return List<dynamic>.from(x['data']);
    return [];
  }

  int id(dynamic x) => int.tryParse('${x['id']}') ?? 0;

  void msg(Object e) => ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
      );

  @override
  void initState() {
    super.initState();
    load();
  }

  Future<void> load() async {
    if (mounted) {
      setState(() => loading = true);
    }

    // Keep the last successful values while refreshing. Each endpoint is
    // independent, so one failed request must not block the other sections.
    var nextSummary = Map<String, dynamic>.from(summary);
    var nextTeachers = List<dynamic>.from(teachers);
    var nextSupervisors = List<dynamic>.from(supervisors);
    var nextWithdrawals = List<dynamic>.from(withdrawals);
    var nextTeacherDues = List<dynamic>.from(teacherDues);
    var nextSupervisorDues = List<dynamic>.from(supervisorDues);
    var nextBonuses = List<dynamic>.from(bonuses);
    var nextSettings = List<dynamic>.from(settings);
    final failures = <String>[];

    Future<void> request(
      String label,
      String endpoint,
      void Function(dynamic response) save,
    ) async {
      try {
        save(await ApiService.get(endpoint));
      } catch (error) {
        failures.add('$label: ${error.toString().replaceFirst('Exception: ', '')}');
      }
    }

    await Future.wait([
      request('ملخص المالية', 'finance/summary', (response) {
        final payload = response is Map && response['data'] is Map
            ? response['data']
            : response;
        if (payload is! Map) {
          throw const FormatException('استجابة ملخص المالية غير صالحة');
        }
        nextSummary = Map<String, dynamic>.from(payload);
      }),
      request('قائمة المدرسين', 'teachers',
          (response) => nextTeachers = list(response)),
      request('قائمة المشرفين', 'supervisors',
          (response) => nextSupervisors = list(response)),
      request('طلبات السحب', 'finance/withdrawals',
          (response) => nextWithdrawals = list(response)),
      request('مستحقات المدرسين', 'finance/teacher-dues',
          (response) => nextTeacherDues = list(response)),
      request('مستحقات المشرفين', 'finance/supervisor-dues',
          (response) => nextSupervisorDues = list(response)),
      request('المكافآت', 'finance/bonuses',
          (response) => nextBonuses = list(response)),
      request('إعدادات السحب', 'finance/withdrawal-settings',
          (response) => nextSettings = list(response)),
    ]);

    if (!mounted) return;
    setState(() {
      summary = nextSummary;
      teachers = nextTeachers;
      supervisors = nextSupervisors;
      withdrawals = nextWithdrawals;
      teacherDues = nextTeacherDues;
      supervisorDues = nextSupervisorDues;
      bonuses = nextBonuses;
      settings = nextSettings;
      loadErrors = failures;
      loading = false;
      hasLoaded = true;
    });
  }

  Future<void> showTeacherDues() async {
    await showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      builder: (sheetContext) => DraggableScrollableSheet(
        expand: false,
        initialChildSize: 0.72,
        minChildSize: 0.4,
        maxChildSize: 0.95,
        builder: (context, controller) => ListView(
          controller: controller,
          padding: const EdgeInsets.all(16),
          children: [
            const Text('مستحقات المدرسين', style: TextStyle(fontSize: 20, fontWeight: FontWeight.bold)),
            const SizedBox(height: 12),
            if (teacherDues.isEmpty)
              const Padding(padding: EdgeInsets.all(20), child: Text('لا توجد مستحقات مسجلة للمدرسين.')),
            ...teacherDues.map((d) => due('مدرس', d, 'teacher')),
          ],
        ),
      ),
    );
  }

  Future<void> pay(String type, dynamic due) async {
    final amount = (double.tryParse('${due['amount'] ?? 0}') ?? 0) - (double.tryParse('${due['paid_amount'] ?? 0}') ?? 0);
    if (amount <= 0) return msg(Exception('المستحق مدفوع بالكامل'));
    try {
      await ApiService.post('finance/dues/$type/${due['id']}/pay', {'amount': amount});
      await load();
    } catch (e) {
      msg(e);
    }
  }

  Future<void> withdrawal() async {
    if (teachers.isEmpty && supervisors.isEmpty) return msg(Exception('أضف مدرسًا أو مشرفًا أولًا.'));
    String type = teachers.isNotEmpty ? 'teacher' : 'supervisor';
    int? recipient = type == 'teacher' ? id(teachers.first) : id(supervisors.first);
    final amount = TextEditingController();
    final notes = TextEditingController();
    final key = GlobalKey<FormState>();
    final ok = await showDialog<bool>(
      context: context,
      builder: (d) => StatefulBuilder(
        builder: (c, set) => AlertDialog(
          title: const Text('طلب سحب'),
          content: Form(
            key: key,
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              DropdownButtonFormField<String>(
                value: type,
                items: const [DropdownMenuItem(value: 'teacher', child: Text('مدرس')), DropdownMenuItem(value: 'supervisor', child: Text('مشرف'))],
                onChanged: (v) => set(() { if (v != null) { type = v; final a = v == 'teacher' ? teachers : supervisors; recipient = a.isEmpty ? null : id(a.first); } }),
              ),
              if ((type == 'teacher' ? teachers : supervisors).isNotEmpty)
                DropdownButtonFormField<int>(
                  value: recipient,
                  items: (type == 'teacher' ? teachers : supervisors).map<DropdownMenuItem<int>>((x) => DropdownMenuItem(value: id(x), child: Text('${x['name'] ?? ''}'))).toList(),
                  onChanged: (v) => set(() => recipient = v),
                ),
              TextFormField(controller: amount, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: const InputDecoration(labelText: 'المبلغ'), validator: (v) => double.tryParse(v ?? '') == null ? 'مبلغ غير صحيح' : null),
              TextFormField(controller: notes, decoration: const InputDecoration(labelText: 'ملاحظات')),
            ]),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(d, false), child: const Text('إلغاء')),
            FilledButton(onPressed: () { if (key.currentState!.validate() && recipient != null) Navigator.pop(d, true); }, child: const Text('إرسال')),
          ],
        ),
      ),
    );
    if (ok == true && recipient != null) {
      try {
        await ApiService.post('finance/withdrawals', {'recipient_type': type, 'recipient_id': recipient, 'amount': double.parse(amount.text), 'notes': notes.text.trim()});
        await load();
      } catch (e) { msg(e); }
    }
    amount.dispose();
    notes.dispose();
  }

  Future<void> status(int rid, String value) async {
    try { await ApiService.put('finance/withdrawals/$rid', {'status': value}); await load(); } catch (e) { msg(e); }
  }

  Future<void> bonus() async {
    if (teachers.isEmpty && supervisors.isEmpty) return msg(Exception('أضف مدرسًا أو مشرفًا أولًا.'));
    String type = teachers.isNotEmpty ? 'teacher' : 'supervisor';
    int? recipient = type == 'teacher' ? id(teachers.first) : id(supervisors.first);
    final name = TextEditingController();
    final amount = TextEditingController();
    final date = TextEditingController(text: DateTime.now().toIso8601String().substring(0, 10));
    final key = GlobalKey<FormState>();
    final ok = await showDialog<bool>(
      context: context,
      builder: (d) => StatefulBuilder(
        builder: (c, set) => AlertDialog(
          title: const Text('إضافة مكافأة'),
          content: Form(key: key, child: Column(mainAxisSize: MainAxisSize.min, children: [
            DropdownButtonFormField<String>(value: type, items: const [DropdownMenuItem(value: 'teacher', child: Text('مدرس')), DropdownMenuItem(value: 'supervisor', child: Text('مشرف'))], onChanged: (v) => set(() { if (v != null) { type = v; final a = v == 'teacher' ? teachers : supervisors; recipient = a.isEmpty ? null : id(a.first); } })),
            if ((type == 'teacher' ? teachers : supervisors).isNotEmpty) DropdownButtonFormField<int>(value: recipient, items: (type == 'teacher' ? teachers : supervisors).map<DropdownMenuItem<int>>((x) => DropdownMenuItem(value: id(x), child: Text('${x['name'] ?? ''}'))).toList(), onChanged: (v) => set(() => recipient = v)),
            TextFormField(controller: name, decoration: const InputDecoration(labelText: 'اسم المكافأة'), validator: (v) => v == null || v.trim().isEmpty ? 'مطلوب' : null),
            TextFormField(controller: amount, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: const InputDecoration(labelText: 'المبلغ'), validator: (v) => double.tryParse(v ?? '') == null ? 'مبلغ غير صحيح' : null),
            TextFormField(controller: date, decoration: const InputDecoration(labelText: 'التاريخ YYYY-MM-DD')),
          ])),
          actions: [TextButton(onPressed: () => Navigator.pop(d, false), child: const Text('إلغاء')), FilledButton(onPressed: () { if (key.currentState!.validate() && recipient != null) Navigator.pop(d, true); }, child: const Text('حفظ'))],
        ),
      ),
    );
    if (ok == true && recipient != null) {
      try { await ApiService.post('finance/bonuses', {'recipient_type': type, 'recipient_id': recipient, 'name': name.text.trim(), 'amount': double.parse(amount.text), 'bonus_date': date.text.trim()}); await load(); } catch (e) { msg(e); }
    }
    for (final c in [name, amount, date]) c.dispose();
  }

  Future<void> setting(dynamic s) async {
    final type = '${s['recipient_type']}';
    bool enabled = s['enabled'] == true;
    final min = TextEditingController(text: '${s['minimum_amount'] ?? 0}');
    final ok = await showDialog<bool>(context: context, builder: (d) => StatefulBuilder(builder: (c, set) => AlertDialog(title: Text(type == 'teacher' ? 'إعداد سحب المدرسين' : 'إعداد سحب المشرفين'), content: Column(mainAxisSize: MainAxisSize.min, children: [SwitchListTile(title: const Text('فتح السحب'), value: enabled, onChanged: (v) => set(() => enabled = v)), TextField(controller: min, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: const InputDecoration(labelText: 'الحد الأدنى'))]), actions: [TextButton(onPressed: () => Navigator.pop(d, false), child: const Text('إلغاء')), FilledButton(onPressed: () => Navigator.pop(d, true), child: const Text('حفظ'))])));
    if (ok == true) { try { await ApiService.post('finance/withdrawal-settings', {'recipient_type': type, 'enabled': enabled, 'minimum_amount': double.tryParse(min.text) ?? 0}); await load(); } catch (e) { msg(e); } }
    min.dispose();
  }

  Widget sum(String t, dynamic d, dynamic p, dynamic r, {VoidCallback? onTap}) => GlassSurface(padding: EdgeInsets.zero, radius: 20, blur: 12,child: ListTile(onTap: onTap, title: Text(t), subtitle: Text('إجمالي: ${d ?? 0} • مدفوع: ${p ?? 0} • متبقي: ${r ?? 0}'), trailing: onTap == null ? null : const Icon(Icons.arrow_downward_rounded)));

  Widget due(String label, dynamic d, String type) {
    final person = type == 'teacher' ? d['teacher'] : d['supervisor'];
    final name = person is Map ? '${person['name'] ?? label}' : label;
    final rem = (double.tryParse('${d['amount'] ?? 0}') ?? 0) - (double.tryParse('${d['paid_amount'] ?? 0}') ?? 0);
    return GlassSurface(padding: EdgeInsets.zero, radius: 20, blur: 12,child: ListTile(title: Text(name), subtitle: Text('${d['amount'] ?? 0} • مدفوع ${d['paid_amount'] ?? 0} • متبقي $rem'), trailing: rem > 0 ? TextButton(onPressed: () => pay(type, d), child: const Text('صرف')) : const Text('مدفوع')));
  }

  @override
  Widget build(BuildContext context) {
    final children = <Widget>[
      if (loading) const LinearProgressIndicator(),
      if (loadErrors.isNotEmpty)
        Container(
          margin: const EdgeInsets.only(bottom: 14),
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            color: Theme.of(context).colorScheme.errorContainer,
            borderRadius: BorderRadius.circular(14),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const Text(
                'تعذر تحميل بعض بيانات المالية',
                style: TextStyle(fontWeight: FontWeight.bold),
              ),
              const SizedBox(height: 6),
              ...loadErrors.map((error) => Padding(
                    padding: const EdgeInsets.only(bottom: 4),
                    child: Text(error),
                  )),
              Align(
                alignment: AlignmentDirectional.centerEnd,
                child: TextButton.icon(
                  onPressed: loading ? null : load,
                  icon: const Icon(Icons.refresh),
                  label: const Text('إعادة المحاولة'),
                ),
              ),
            ],
          ),
        ),
      sum('مستحقات المدرسين', summary['teacher_due'], summary['teacher_paid'], summary['teacher_remaining'], onTap: showTeacherDues),
      sum('مستحقات المشرفين', summary['supervisor_due'], summary['supervisor_paid'], summary['supervisor_remaining']),
      const SizedBox(height: 12),
      const Text('مستحقات المدرسين', style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold)),
      ...teacherDues.map((d) => due('مدرس', d, 'teacher')),
      const SizedBox(height: 12),
      const Text('مستحقات المشرفين', style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold)),
      ...supervisorDues.map((d) => due('مشرف', d, 'supervisor')),
      const SizedBox(height: 12),
      const Text('طلبات السحب', style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold)),
      ...withdrawals.map((w) => GlassSurface(padding: EdgeInsets.zero, radius: 20, blur: 12,child: ListTile(title: Text('${w['recipient_type'] ?? ''} #${w['recipient_id'] ?? ''}'), subtitle: Text('${w['amount'] ?? 0} • ${w['status'] ?? ''}'), trailing: w['status'] == 'paid' || w['status'] == 'rejected' ? null : PopupMenuButton<String>(onSelected: (s) => status(id(w), s), itemBuilder: (_) => const [PopupMenuItem(value: 'approved', child: Text('اعتماد')), PopupMenuItem(value: 'rejected', child: Text('رفض')), PopupMenuItem(value: 'paid', child: Text('تم الدفع'))])))),
      const SizedBox(height: 12),
      const Text('المكافآت', style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold)),
      ...bonuses.map((b) => ListTile(title: Text('${b['name'] ?? 'مكافأة'}'), subtitle: Text('${b['recipient_type'] ?? ''} • ${b['bonus_date'] ?? ''}'), trailing: Text('${b['amount'] ?? 0}'))),
      ...settings.map((s) => GlassSurface(padding: EdgeInsets.zero, radius: 20, blur: 12,child: ListTile(title: Text(s['recipient_type'] == 'teacher' ? 'إعداد سحب المدرسين' : 'إعداد سحب المشرفين'), subtitle: Text('الحد الأدنى: ${s['minimum_amount'] ?? 0} • ${s['enabled'] == true ? 'مفتوح' : 'مغلق'}'), trailing: IconButton(onPressed: () => setting(s), icon: const Icon(Icons.settings))))),
    ];
    return Scaffold(
      appBar: AppBar(title: const Text('المالية والمستحقات'), actions: [IconButton(onPressed: load, icon: const Icon(Icons.refresh))]),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => showModalBottomSheet(
          context: context,
          builder: (c) => SafeArea(child: Column(mainAxisSize: MainAxisSize.min, children: [
            ListTile(leading: const Icon(Icons.payments), title: const Text('طلب سحب'), onTap: () { Navigator.pop(c); withdrawal(); }),
            ListTile(leading: const Icon(Icons.card_giftcard), title: const Text('إضافة مكافأة'), onTap: () { Navigator.pop(c); bonus(); }),
          ])),
        ),
        icon: const Icon(Icons.add),
        label: const Text('إضافة'),
      ),
      body: loading && !hasLoaded
          ? const Center(child: CircularProgressIndicator())
          : RefreshIndicator(
              onRefresh: load,
              child: ListView(
                padding: const EdgeInsets.all(16),
                children: children,
              ),
            ),
    );
  }
}
