import 'dart:io';

import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';

import '../../../core/constants/app_colors.dart';

/*
    One video with a report, within the size limit the server sets.

    The panel asked for video evidence "with a file size limit". A video over
    it is refused here, before anything is sent, with its size and the limit,
    rather than after a long upload.
*/
class EvidenceVideo extends StatefulWidget {
  const EvidenceVideo({
    super.key,
    required this.video,
    required this.onChanged,
    required this.maxMb,
  });

  final XFile? video;
  final ValueChanged<XFile?> onChanged;
  final int maxMb;

  @override
  State<EvidenceVideo> createState() => _EvidenceVideoState();
}

class _EvidenceVideoState extends State<EvidenceVideo> {
  String? _error;

  static String _mb(int bytes) => (bytes / (1024 * 1024)).toStringAsFixed(bytes < 10 * 1024 * 1024 ? 1 : 0);

  Future<void> _pick() async {
    final picked = await ImagePicker().pickVideo(source: ImageSource.gallery);
    if (picked == null || !mounted) return;

    final bytes = await File(picked.path).length();
    if (!mounted) return;
    if (bytes > widget.maxMb * 1024 * 1024) {
      setState(() => _error = 'This video is ${_mb(bytes)} MB. Choose one up to ${widget.maxMb} MB.');
      return;
    }

    setState(() => _error = null);
    widget.onChanged(picked);
  }

  @override
  Widget build(BuildContext context) {
    final video = widget.video;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          'Video (Optional, up to ${widget.maxMb} MB)',
          style: const TextStyle(fontSize: 12.5, fontWeight: FontWeight.w600, color: AppColors.neutral700),
        ),
        const SizedBox(height: 8),
        if (video == null)
          OutlinedButton.icon(
            onPressed: _pick,
            icon: const Icon(Icons.videocam_outlined, size: 18),
            label: const Text('Add Video'),
            style: OutlinedButton.styleFrom(
              foregroundColor: AppColors.neutral700,
              side: const BorderSide(color: AppColors.neutral300),
              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
            ),
          )
        else
          Container(
            padding: const EdgeInsets.fromLTRB(12, 4, 4, 4),
            decoration: BoxDecoration(
              borderRadius: BorderRadius.circular(10),
              border: Border.all(color: AppColors.neutral300),
            ),
            child: Row(
              children: [
                const Icon(Icons.videocam_outlined, size: 18, color: AppColors.neutral600),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    video.name,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(fontSize: 13, color: AppColors.neutral800),
                  ),
                ),
                IconButton(
                  tooltip: 'Remove',
                  icon: const Icon(Icons.close, size: 18),
                  onPressed: () => widget.onChanged(null),
                ),
              ],
            ),
          ),
        if (_error != null)
          Padding(
            padding: const EdgeInsets.only(top: 6),
            child: Text(_error!, style: const TextStyle(fontSize: 12, color: AppColors.error)),
          ),
      ],
    );
  }
}
