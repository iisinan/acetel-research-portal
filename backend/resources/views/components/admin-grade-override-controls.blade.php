@props(['milestone', 'studentName' => 'Candidate', 'compact' => false])
@php
    $approvals = is_array($milestone->approvals) ? $milestone->approvals : (json_decode((string) $milestone->approvals, true) ?: []);
    $overrideVerdict = strtolower((string) ($approvals['admin_grade_override']['verdict'] ?? ''));
    $overrideVerdict = in_array($overrideVerdict, ['pass', 'fail'], true) ? $overrideVerdict : null;
    $safeName = addslashes($studentName);
@endphp
@if(auth()->user()?->hasRole('Admin') && $milestone->status !== 'approved')
    <div class="{{ $compact ? 'flex items-center gap-1 flex-wrap mt-1.5' : 'pt-2.5 border-t border-slate-100 flex items-center justify-between gap-2' }}">
        @if(!$compact)
            <span class="text-[10px] font-black uppercase tracking-wider text-slate-400 shrink-0">
                Admin Override:
            </span>
        @else
            <span class="text-[9px] font-black uppercase tracking-wider text-slate-400 mr-0.5">Override:</span>
        @endif
        <div class="inline-flex items-center gap-1">
            <form action="{{ route('milestones.override_grade', $milestone) }}" method="POST" class="inline">
                @csrf
                <input type="hidden" name="verdict" value="pass">
                <button type="submit"
                    data-confirm="Override grade to PASS for {{ $safeName }}? Clicking End Slot / End Presentation will finalize this candidate as PASS."
                    data-confirm-title="Override Grade: PASS"
                    data-confirm-type="success"
                    data-confirm-btn="Set PASS"
                    title="Override student grade to PASS"
                    class="{{ $compact ? 'px-1.5 py-0.5 text-[9px]' : 'px-2.5 py-1 text-[10px]' }} rounded-lg font-black uppercase tracking-wider border transition-all cursor-pointer {{ $overrideVerdict === 'pass' ? 'bg-emerald-600 text-white border-emerald-600 shadow-2xs ring-2 ring-emerald-200' : 'bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border-emerald-200' }}">
                    Pass
                </button>
            </form>
            <form action="{{ route('milestones.override_grade', $milestone) }}" method="POST" class="inline">
                @csrf
                <input type="hidden" name="verdict" value="fail">
                <button type="submit"
                    data-confirm="Override grade to FAIL for {{ $safeName }}? Clicking End Slot / End Presentation will finalize this candidate as FAIL (repeat required)."
                    data-confirm-title="Override Grade: FAIL"
                    data-confirm-type="danger"
                    data-confirm-btn="Set FAIL"
                    title="Override student grade to FAIL"
                    class="{{ $compact ? 'px-1.5 py-0.5 text-[9px]' : 'px-2.5 py-1 text-[10px]' }} rounded-lg font-black uppercase tracking-wider border transition-all cursor-pointer {{ $overrideVerdict === 'fail' ? 'bg-rose-600 text-white border-rose-600 shadow-2xs ring-2 ring-rose-200' : 'bg-rose-50 hover:bg-rose-100 text-rose-700 border-rose-200' }}">
                    Fail
                </button>
            </form>
            @if($overrideVerdict)
                <form action="{{ route('milestones.override_grade', $milestone) }}" method="POST" class="inline">
                    @csrf
                    <input type="hidden" name="verdict" value="clear">
                    <button type="submit"
                        data-confirm="Clear the Admin grade override for {{ $safeName }} and restore examiner panel outcome?"
                        data-confirm-title="Reset Grade Override"
                        data-confirm-type="warning"
                        data-confirm-btn="Reset"
                        title="Reset to examiner panel grade"
                        class="{{ $compact ? 'px-1.5 py-0.5 text-[9px]' : 'px-2 py-1 text-[10px]' }} rounded-lg font-bold bg-slate-100 hover:bg-slate-200 text-slate-600 border border-slate-200 transition-all cursor-pointer">
                        Reset
                    </button>
                </form>
            @endif
        </div>
    </div>
@endif
