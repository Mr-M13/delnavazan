<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

use Delnavazan\Platform\Portals\PortalReadQuery;

/** Transaction and persistence boundary dedicated to direct (no-intro) canonical enrolment. */
final class DirectEnrolmentRepository {
    private string $prefix;
    public function __construct(){global $wpdb;$this->prefix=$wpdb->prefix.'dzn_';}
    public function begin():void{global $wpdb;if($wpdb->query('START TRANSACTION')===false)throw new \RuntimeException('Transaction start failed');}
    public function commit():void{global $wpdb;if($wpdb->query('COMMIT')===false)throw new \RuntimeException('Transaction commit failed');}
    public function rollback():void{global $wpdb;$wpdb->query('ROLLBACK');}
    public function commandForDigest(string$digest):?object{global$wpdb;$row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->prefix}enrolment_direct_commands WHERE command_key_digest=%s",$digest));PortalReadQuery::assertClean();return$row;}
    public function materializeAndLockIdentityRoot(int$studentId,int$courseId,int$actor,string$now):object{
        global$wpdb;$sql=$wpdb->prepare("INSERT INTO {$this->prefix}enrolment_identity_roots(student_id,course_id,created_at,created_by) VALUES(%d,%d,%s,%d) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)",$studentId,$courseId,$now,$actor);if($wpdb->query($sql)===false)throw new \RuntimeException('Enrolment identity root persistence failed: '.$wpdb->last_error);$id=(int)$wpdb->insert_id;if($id<1)$id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->prefix}enrolment_identity_roots WHERE student_id=%d AND course_id=%d",$studentId,$courseId));$row=$this->row('enrolment_identity_roots',$id,true);if(!$row||(int)$row->student_id!==$studentId||(int)$row->course_id!==$courseId)throw new \RuntimeException('Enrolment identity root lock failed');return$row;
    }
    public function student(int$id,bool$lock):?object{return$this->row('students',$id,$lock);}
    public function course(int$id,bool$lock):?object{return$this->row('courses',$id,$lock);}
    public function teacher(int$id,bool$lock):?object{return$this->row('teachers',$id,$lock);}
    /** The no-duplicate guard: an existing live canonical enrolment for this student+course. */
    public function canonicalEnrolment(int$studentId,int$courseId,bool$lock):?object{global$wpdb;$suffix=$lock?' FOR UPDATE':'';$row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->prefix}enrolments WHERE student_id=%d AND course_id=%d AND record_model='canonical_student_course_v1' AND status='canonical' AND applicable_slot=1 AND archived_at IS NULL ORDER BY id ASC LIMIT 1{$suffix}",$studentId,$courseId));PortalReadQuery::assertClean();return$row;}
    /** Refuse a direct enrolment that would duplicate a live legacy/imported enrolment (mirrors HistoricalEnrolmentImportService::assertNoDuplicate). */
    public function activeLegacyEnrolment(int$studentId,int$courseId,int$teacherId,bool$lock):?object{global$wpdb;$suffix=$lock?' FOR UPDATE':'';$row=$wpdb->get_row($wpdb->prepare("SELECT e.* FROM {$this->prefix}enrolments e WHERE e.student_id=%d AND e.course_id=%d AND e.teacher_id=%d AND e.record_model='legacy_phase1' AND e.archived_at IS NULL AND EXISTS (SELECT 1 FROM {$this->prefix}terms t WHERE t.enrolment_id=e.id AND t.archived_at IS NULL AND t.status NOT IN ('completed','cancelled','archived')) ORDER BY e.id ASC LIMIT 1{$suffix}",$studentId,$courseId,$teacherId));PortalReadQuery::assertClean();return$row;}
    public function enrolmentById(int$id):?object{return$this->row('enrolments',$id,false);}
    public function lifecycleForEnrolment(int$id):array{global$wpdb;$rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->prefix}enrolment_lifecycle_events WHERE enrolment_id=%d ORDER BY event_sequence ASC,id ASC",$id));PortalReadQuery::assertClean();return$rows?:array();}
    public function insertCanonical(array$data):int{return$this->insert('enrolments',$data,'Direct Enrolment persistence failed');}
    public function assignReference(int$id,string$reference):void{global$wpdb;if($wpdb->update($this->prefix.'enrolments',array('reference_code'=>$reference),array('id'=>$id,'reference_code'=>null))!==1)throw new \RuntimeException('Direct Enrolment reference assignment failed');}
    public function insertLifecycleEvent(array$data):int{return$this->insert('enrolment_lifecycle_events',$data,'Enrolment lifecycle evidence persistence failed');}
    public function insertCommand(array$data):int{return$this->insert('enrolment_direct_commands',$data,'Direct enrolment command persistence failed');}
    public function isDuplicate(\Throwable$e):bool{global$wpdb;return str_contains(strtolower($e->getMessage().' '.$wpdb->last_error),'duplicate');}
    private function row(string$table,int$id,bool$lock):?object{global$wpdb;$suffix=$lock?' FOR UPDATE':'';$row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->prefix}{$table} WHERE id=%d{$suffix}",$id));PortalReadQuery::assertClean();return$row;}
    private function insert(string$table,array$data,string$message):int{global$wpdb;$show=$wpdb->suppress_errors(true);$ok=$wpdb->insert($this->prefix.$table,$data);$error=$wpdb->last_error;$wpdb->suppress_errors($show);if($ok===false)throw new \RuntimeException($message.': '.$error);return(int)$wpdb->insert_id;}
}
