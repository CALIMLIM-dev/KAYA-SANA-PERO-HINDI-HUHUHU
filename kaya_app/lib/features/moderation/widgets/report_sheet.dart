import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/kaya_popup.dart';
import 'package:image_picker/image_picker.dart';
import '../../../core/widgets/loading.dart';

import '../../../core/constants/app_colors.dart';
import '../../../core/widgets/app_toast.dart';
import '../../../data/services/api_client.dart';
import 'evidence_photos.dart';
import 'evidence_video.dart';

/// Reports another user.
///
/// This replaces a dialog that asked "are you sure?", showed "Report submitted.
/// Thank you." and sent nothing at all. Someone reporting harassment was told
/// it had been received while no report existed — worse than having no button,
/// because it stops them from telling anyone who could act.
///
/// Reasons are fetched from the server rather than listed here, so the app can
/// only send codes the moderation queue knows how to display.
class ReportSheet extends StatefulWidget {
  const ReportSheet({
    super.key,
    required this.reportedId,
    required this.reportedName,
    this.subjectType,
    this.subjectId,
    this.initialReason,
  });

  final int reportedId;
  final String reportedName;

  /// What the report is about, when it is not the account itself.
  final String? subjectType;
  final int? subjectId;

  /// Picked already, as Report a Problem on a hire picks "work was not done".
  final String? initialReason;

  static Future<void> show(
    BuildContext context, {
    required int reportedId,
    required String reportedName,
    String? subjectType,
    int? subjectId,
    String? initialReason,
  }) {
    return showKayaPopup<void>(
      context,
      builder: (_) => ReportSheet(
        reportedId: reportedId,
        reportedName: reportedName,
        subjectType: subjectType,
        subjectId: subjectId,
        initialReason: initialReason,
      ),
    );
  }

  @override
  State<ReportSheet> createState() => _ReportSheetState();
}

class _ReportSheetState extends State<ReportSheet> {
  final ApiClient _api = ApiClient();
  final TextEditingController _details = TextEditingController();

  List<Map<String, dynamic>> _reasons = const [];

  /// Screenshots or photos, up to three. The panel asked for substantial
  /// supporting evidence; a picture of what happened is the most of it.
  final List<XFile> _photos = [];

  /// One video, up to the server's limit (sent with the reasons).
  XFile? _video;
  int _videoMaxMb = 25;
  static const _minDetails = 20;
  String? _selected;
  bool _loading = true;
  bool _submitting = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _selected = widget.initialReason;
    _loadReasons();
  }

  @override
  void dispose() {
    _details.dispose();
    super.dispose();
  }

  Future<void> _loadReasons() async {
    try {
      // Only the reasons that fit what is being reported: a review is never
      // reported for not showing up.
      final response = await _api.get('/report-reasons',
          queryParameters: {'type': ?widget.subjectType});
      final list = (response.data['data']['reasons'] as List)
          .cast<Map<String, dynamic>>()
          .toList();
      if (!mounted) return;
      setState(() {
        _reasons = list;
        _videoMaxMb = (response.data['data']['video_max_mb'] as num?)?.toInt() ?? _videoMaxMb;
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        _error = 'Could not load the list of reasons. Check your connection.';
      });
    }
  }

  /*
      What happened, always.

      Only "something else" used to need words, so most reports reached the
      team as a category and nothing more. A reason code is not evidence.
  */
  bool get _detailsEnough => _details.text.trim().length >= _minDetails;

  bool get _canSubmit => _selected != null && !_submitting && _detailsEnough;


  Future<void> _submit() async {
    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      final fields = <String, dynamic>{
        'reported_id': widget.reportedId,
        'reason_code': _selected,
        'description': _details.text.trim(),
        if (widget.subjectType != null) 'subject_type': widget.subjectType,
        if (widget.subjectId != null) 'subject_id': widget.subjectId,
      };

      await _api.post(
        '/reports',
        data: _photos.isEmpty && _video == null
            ? fields
            : FormData.fromMap({
                ...fields,
                if (_photos.isNotEmpty) 'photos': await EvidencePhotos.files(_photos),
                if (_video != null) 'video': await MultipartFile.fromFile(_video!.path, filename: _video!.name),
              }, ListFormat.multiCompatible),
      );

      if (!mounted) return;
      Navigator.pop(context);
      AppToast.success(context, 'Report sent. Our team will review it.');
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _submitting = false;
        _error = e.toString().replaceFirst('Exception: ', '');
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final bottomInset = MediaQuery.of(context).viewInsets.bottom;

    return Padding(
      padding: EdgeInsets.only(bottom: bottomInset),
      child: Container(
        constraints: BoxConstraints(
          maxHeight: MediaQuery.of(context).size.height * 0.85,
        ),
        decoration: const BoxDecoration(
          color: Colors.white,
          borderRadius: BorderRadius.vertical(top: Radius.circular(20)),
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(20, 12, 20, 4),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    'Report ${widget.reportedName}',
                    style: const TextStyle(
                      fontSize: 18,
                      fontWeight: FontWeight.w700,
                      color: AppColors.neutral900,
                    ),
                  ),
                ],
              ),
            ),
            Flexible(child: _buildBody()),
            _buildFooter(),
          ],
        ),
      ),
    );
  }

  Widget _buildBody() {
    if (_loading) {
      return const Padding(
        padding: EdgeInsets.symmetric(vertical: 48),
        child: Loading(),
      );
    }

    if (_reasons.isEmpty) {
      return Padding(
        padding: const EdgeInsets.fromLTRB(20, 32, 20, 32),
        child: Column(
          children: [
            Icon(Icons.wifi_off_rounded, size: 32, color: AppColors.neutral400),
            const SizedBox(height: 12),
            Text(
              _error ?? 'Could not load the list of reasons.',
              textAlign: TextAlign.center,
              style: TextStyle(fontSize: 13.5, color: AppColors.neutral600),
            ),
            const SizedBox(height: 16),
            OutlinedButton(
              onPressed: () {
                setState(() {
                  _loading = true;
                  _error = null;
                });
                _loadReasons();
              },
              child: const Text('Try Again'),
            ),
          ],
        ),
      );
    }

    return ListView(
      shrinkWrap: true,
      padding: const EdgeInsets.fromLTRB(20, 12, 20, 8),
      children: [
        // One dropdown, and everything else on screen from the start.
        DropdownButtonFormField<String>(
          initialValue: _selected,
          isExpanded: true,
          hint: const Text('Choose a reason', style: TextStyle(fontSize: 13.5)),
          items: [
            for (final reason in _reasons)
              DropdownMenuItem(
                value: reason['code'] as String,
                child: Text(reason['label'] as String,
                    style: const TextStyle(fontSize: 13.5), overflow: TextOverflow.ellipsis),
              ),
          ],
          onChanged: (code) => setState(() => _selected = code),
          decoration: InputDecoration(
            labelText: 'Reason',
            border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
            contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
          ),
        ),
        const SizedBox(height: 12),
        ...[
          TextField(
            controller: _details,
            maxLines: 3,
            maxLength: 1000,
            onChanged: (_) => setState(() {}),
            decoration: InputDecoration(
              hintText: 'What happened?',
              helperText: _detailsEnough
                  ? null
                  : 'At least $_minDetails characters '
                      '(${_details.text.trim().length}/$_minDetails)',
              hintStyle: TextStyle(fontSize: 13.5, color: AppColors.neutral400),
              border: OutlineInputBorder(
                borderRadius: BorderRadius.circular(12),
                borderSide: BorderSide(color: AppColors.neutral300),
              ),
              enabledBorder: OutlineInputBorder(
                borderRadius: BorderRadius.circular(12),
                borderSide: BorderSide(color: AppColors.neutral300),
              ),
              contentPadding: const EdgeInsets.all(14),
            ),
            style: const TextStyle(fontSize: 13.5),
          ),
          const SizedBox(height: 4),
          _buildPhotos(),
          const SizedBox(height: 14),
          EvidenceVideo(
            video: _video,
            maxMb: _videoMaxMb,
            onChanged: (video) => setState(() => _video = video),
          ),
        ],
        if (_error != null && _reasons.isNotEmpty)
          Padding(
            padding: const EdgeInsets.only(top: 4),
            child: Text(
              _error!,
              style: const TextStyle(fontSize: 12, color: AppColors.error),
            ),
          ),
      ],
    );
  }

  Widget _buildPhotos() {
    return EvidencePhotos(
      photos: _photos,
      label: 'Photos (Optional)',
      onChanged: (photos) => setState(() => _photos
        ..clear()
        ..addAll(photos)),
    );
  }
  Widget _buildFooter() {
    return Container(
      padding: const EdgeInsets.all(20),
      decoration: BoxDecoration(
        border: Border(top: BorderSide(color: AppColors.neutral200)),
      ),
      child: SafeArea(
        top: false,
        child: Row(
          children: [
            Expanded(
              child: OutlinedButton(
                onPressed: _submitting ? null : () => Navigator.pop(context),
                style: OutlinedButton.styleFrom(
                  foregroundColor: AppColors.neutral600,
                  side: BorderSide(color: AppColors.neutral300),
                  padding: const EdgeInsets.symmetric(vertical: 14),
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(12),
                  ),
                ),
                child: const Text('Cancel'),
              ),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: ElevatedButton(
                onPressed: _canSubmit ? _submit : null,
                style: ElevatedButton.styleFrom(
                  backgroundColor: AppColors.error,
                  foregroundColor: Colors.white,
                  disabledBackgroundColor: AppColors.neutral300,
                  padding: const EdgeInsets.symmetric(vertical: 14),
                  elevation: 0,
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(12),
                  ),
                ),
                child: _submitting
                    ? const SmallSpinner.white()
                    : const Text('Send Report'),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
