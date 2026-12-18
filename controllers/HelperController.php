<?php

namespace app\controllers;

use app\models\ClassSubject;
use Yii;
use app\models\Department;
use app\models\SchoolClass;
use app\models\search\DepartmentSearch;
use Exception;
use yii\db\Transaction;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\filters\VerbFilter;

/**
 * HelperController implements operations to process settings
 */
class HelperController extends Controller
{
    /**
     * @inheritDoc
     */
    public function behaviors()
    {
        return array_merge(
            parent::behaviors(),
            [
                'verbs' => [
                    'class' => VerbFilter::className(),
                    'actions' => [
                        'delete' => ['POST'],
                    ],
                ],
            ]
        );
    }

    private function createFullbackup(){
        try{
            $backupname="Gesamtbackup-Jahreswechsel";
            
            $filepath = Yii::$app->params["backupDirectory"] . "full/". date("Ymd-His", time())  . "_" . $backupname . "_" . Yii::$app->user->id . ".sql";
            $tables = array();
            $tables = Yii::$app->db->schema->getTableNames();
            $return = '';

            foreach ($tables as $table) {

                $result = Yii::$app->db->createCommand('SELECT * FROM ' . $table)->query();    
                $return.= "DELETE FROM " . $table . ";\n";            
                foreach ($result as $row) {        
                    $return.= 'REPLACE INTO ' . $table . ' VALUES(';        
                    foreach ($row as $data) {        
                        $data = addslashes($data);        
                        // Updated to preg_replace to suit PHP5.3 +        
                        $data = preg_replace("/\n/", "\\n", $data);

                        if (isset($data)) {    
                            $return.= '"' . $data . '"';    
                        } else {    
                            $return.= '""';    
                        }        
                        $return.= ',';    
                    }
        
                    $return = substr($return, 0, strlen($return) - 1);    
                    $return.= ");\n";    
                }    
                $return.="\n\n\n";    
            }
        
            //save file    
            $handle = fopen($filepath, 'w+');    
            fwrite($handle, $return);    
            fclose($handle);

            Yii::$app->session->setFlash('success', "Voll-Backup wurde erfolgreich vorgenommen.");
        } catch(Exception $ex){
            Yii::$app->session->setFlash('error', "Voll-Backup fehlgeschlagen. " . $ex->getMessage() . " (Line: " . $ex->getLine() . ")");
        }
    }

    public function actionProcessToNextYear(){

        // Full-Backup
        $this->createFullbackup();

        $transaction = Yii::$app->db->beginTransaction();
        try{
            echo "Verarbeitung starten";
            /*
            folgende Aktionen werden mit Hilfe von DB Transaction umgesetzt
                - Fächer/Klassenkombinationen des aktuellen Jahres analysieren und in temp_subjectPerYear schreiben
                - Klassenaufsteigen lassen (außer Abteilung TEMP)
                - ausgeschiedene Klassen löschen (6. Jahrgang der Höheren Abteilungen, ...)
                - neue "erste" Klassen erstellen (Höhere Abteilungen, Fachschulen)
                - Fächer löschen, die im neuen Schuljahr nicht mehr unterrichtet werden.
                - Fächer hinzufügen, die im neuen Schuljahr HINZUKOMMEN
                - Stundenausmaß aus dem Vorjahr übernehmen (Info mehr/weniger Stunden)
            */

           $this->ProcessToNextYearMoveCurrentTeacherAndSubjectCombination();

            $transaction->commit();
        } catch(Exception $e){
            Yii::error($e->getMessage() . " (Line: " . $e->getLine() . ")", "BN");
            echo "<br /><b>FEHLER: Rollback wird vorgenommen!</b>";
            $transaction->rollBack();
        }
    }


    /**
     * ProcessToNextYearMoveCurrentTeacherAndSubjectCombination
     *
     * @return void
     */
    private function ProcessToNextYearMoveCurrentTeacherAndSubjectCombination(){
         // Fächerkombinationen in temporärer Tabelle erstellen
                Yii::$app->db->createCommand("DELETE from temp_subjectPerYear;")->execute();
                echo "<br /> - alte Klassen/Fächer Kombination wurde aus der DB entfernt";

                $tempSaveSubjectClass = "INSERT INTO temp_subjectPerYear (class, subject, t1, t2, t3, t4) 
                                            SELECT distinct(CONCAT(LEFT(class,1), 'x', SUBSTRING(class,3))), 
                                                subject,
                                                SUM(class_subject.hours),
                                                CONCAT(LEFT(class,1), 'x', SUBSTRING(class,3), class_subject.subject),
                                                COUNT((class_subject.class)),
                                                (SUM(class_subject.hours) / COUNT((class_subject.class)))
                                            FROM class_subject
                                                join school_class on class_subject.class = school_class.id
                                            WHERE class REGEXP '^[1-9](A)'
                                                AND school_class.department NOT IN ('TEMP')
                                                GROUP BY CONCAT(LEFT(class,1), 'x', SUBSTRING(class,3), subject);";

                Yii::$app->db->createCommand($tempSaveSubjectClass)->execute();
                echo "<br /> - Klassen/Fächer Kombination wurde in DB (Tabelle: temp_subjectPerYear) gespeichert";

            // Klassen aufsteigen lassen
                Yii::$app->db->createCommand("UPDATE school_class 
                                                SET id = CONCAT(LEFT(id, 1)+1, SUBSTRING(id,2)), classname = CONCAT(LEFT(classname, 1)+1, SUBSTRING(classname,2)) 
                                                WHERE classname REGEXP '^[1-9]'
                                                AND department not in ('TEMP') 
                                                ORDER BY id desc;")->execute();
                echo "<br /> - Klassen und Einheiten aktualisiert (ins neue Schuljahr übernommen).";

                
            // Abschlussklassen der höheren Abteilungen löschen
                Yii::$app->db->createCommand("UPDATE school_class set annual_value = 0 WHERE id REGEXP '^5[A-Z]H'; ")->execute();
                echo "<br /> - 5. Klassen der höheren Abteilungen mit einem Jahreswert von 0 setzen";

            // Abschlussklassen der höheren Abteilungen löschen
                Yii::$app->db->createCommand("DELETE from school_class WHERE id REGEXP '^6[A-Z]H'; ")->execute();
            // Abschlussklassen der Fachschulen löschen
                Yii::$app->db->createCommand("DELETE from school_class WHERE id REGEXP '^7[A-Z](A|K)'; ")->execute();
                Yii::$app->db->createCommand("DELETE from school_class WHERE id REGEXP '^5AFME'; ")->execute();
                
                echo "<br /> - ausgeschiedene Klassen gelöscht.";

            // neue 1. Klassen erstellen
                Yii::$app->db->createCommand("INSERT INTO school_class (`id`, `classname`, `department`, `period`, `class_head`, `info`, `updated_at`, `created_at`) 
                                                VALUES ('1AHIT', '1.a Informationstechnologie', 'IT', '', '?', '', unix_timestamp(), unix_timestamp());")->execute();

                Yii::$app->db->createCommand("INSERT INTO school_class (`id`, `classname`, `department`, `period`, `class_head`, `info`, `updated_at`, `created_at`) 
                                                VALUES ('1AHET', '1.a Elektrotechnik', 'ETEC', '', '?', '', unix_timestamp(), unix_timestamp());")->execute();

                Yii::$app->db->createCommand("INSERT INTO school_class (`id`, `classname`, `department`, `period`, `class_head`, `info`, `updated_at`, `created_at`) 
                                                VALUES ('1AHMBA', '1.a Maschinenbau', 'AUT', '', '?', '', unix_timestamp(), unix_timestamp());")->execute();

                Yii::$app->db->createCommand("INSERT INTO school_class (`id`, `classname`, `department`, `period`, `class_head`, `info`, `updated_at`, `created_at`) 
                                                VALUES ('1BHMBA', '1.b Maschinenbau', 'AUT', '', '?', '', unix_timestamp(), unix_timestamp());")->execute();

                Yii::$app->db->createCommand("INSERT INTO school_class (`id`, `classname`, `department`, `period`, `class_head`, `info`, `updated_at`, `created_at`) 
                                                VALUES ('1AHWIM', '1.a Wirtschaftsingenieure', 'WING', '', '?', '', unix_timestamp(), unix_timestamp());")->execute();

                Yii::$app->db->createCommand("INSERT INTO school_class (`id`, `classname`, `department`, `period`, `class_head`, `info`, `updated_at`, `created_at`) 
                                                VALUES ('1BHWIM', '1.b Wirtschaftsingenieure', 'WING', '', '?', '', unix_timestamp(), unix_timestamp());")->execute();

                // Zusatzklassen für Abteilungen: AUF, ME
                echo "<br /> - neue erste Klassen erstellt.";

                Yii::$app->db->createCommand("INSERT INTO school_class (`id`, `classname`, `department`, `period`, `class_head`, `info`, `updated_at`, `created_at`) 
                                                VALUES ('1AFME', '1. FS-Mechatronik Fussball', 'ME', '', '?', '', unix_timestamp(), unix_timestamp());")->execute();
                                                
                Yii::$app->db->createCommand("INSERT INTO school_class (`id`, `classname`, `department`, `period`, `annual_value`, `class_head`, `info`, `updated_at`, `created_at`) 
                                                VALUES ('2AAME', '2. Sem. Aufbaulehrgang', 'AUF', '', '0.5', '?', '', unix_timestamp(), unix_timestamp());")->execute();
                Yii::$app->db->createCommand("INSERT INTO school_class (`id`, `classname`, `department`, `period`, `annual_value`, `class_head`, `info`, `updated_at`, `created_at`) 
                                                VALUES ('3AKME', '3. Sem. Kolleg Mechatronik', 'AUF', '', '0.5', '?', '', unix_timestamp(), unix_timestamp());")->execute();

            /*************************************************************
                Fächer bereinigen
            */

            // Fächer löschen, die im neuen Schuljahr nicht mehr unterrichtet werden.
                /*
                Script für 2024
                Yii::$app->db->createCommand("DELETE class_subject from class_subject 
                                                JOIN school_class on class_subject.class = school_class.id 
                                                WHERE  
                                                    (class_subject.class != '5AHIT')
                                                    AND (class_subject.class != '4AHET')
                                                    AND (class_subject.class not in (select id from school_class where department='TEMP'))
                                                    AND concat(LEFT(class, 1), 'x', SUBSTRING(class,3), subject) NOT IN (SELECT concat(temp_subjectPerYear.class, temp_subjectPerYear.subject) FROM temp_subjectPerYear);")->execute();
                                                    */
                Yii::$app->db->createCommand("DELETE class_subject from class_subject 
                    JOIN school_class on class_subject.class = school_class.id 
                    WHERE  
                        (class_subject.class not in (select id from school_class where department='TEMP' OR class like '1%'))
                        AND concat(LEFT(class, 1), 'x', SUBSTRING(class,3), subject) NOT IN (SELECT concat(temp_subjectPerYear.class, temp_subjectPerYear.subject) FROM temp_subjectPerYear);")->execute();


            // Fächer hinzufügen, die im neuen Schuljahr HINZUKOMMEN
                Yii::$app->db->createCommand("INSERT INTO `class_subject` (`id`, `class`, `subject`, `group`, `hours`, `teacher`, `classroom`, `updated_at`, `created_at`) 
                                    SELECT concat(RIGHT(UNIX_TIMESTAMP(),5), '" . uniqid() . "', school_class.id, temp_subjectPerYear.subject), 
                                            school_class.id, 
                                            temp_subjectPerYear.subject, 
                                            '', 
                                            0, 
                                            '?', 
                                            '',
                                            UNIX_TIMESTAMP(), 
                                            UNIX_TIMESTAMP()  
                                        FROM temp_subjectPerYear
                                        JOIN school_class ON (concat(left(temp_subjectPerYear.class,1) ,SUBSTRING(temp_subjectPerYear.class,3)) = concat(LEFT(school_class.id, 1),SUBSTRING(school_class.id,3)))
                                        WHERE
                                            concat(temp_subjectPerYear.class, temp_subjectPerYear.subject) not IN (select concat(LEFT(class, 1), 'x', SUBSTRING(class,3), subject)  FROM class_subject);")->execute();

            
                echo "<br /> - neue Fächer in höhreren Klassen hinzugefügt.";

                
                // Prüfen ob Zusatzlehrer benötigt werden (Mehrstunden / Klassenteilungen)
                // Bsp: Klassenteilung in der 1. Klasse (Bsp: Englisch)

                // t3 ... Anzahl der Lehrer im Unterrichtsfach
                /*
                $arrMultipleTeachers = Yii::$app->db->createCommand("SELECT *
                                                                        FROM temp_subjectPerYear
                                                                        WHERE t3 > 1")->queryAll();

                foreach($arrMultipleTeachers as $itemMultiTeacher){

                    $buchstaben = ["A", "B", "C"];

                    foreach ($buchstaben as $buchstabe) {
                        $currentClass = str_replace("x", $buchstabe, $itemMultiTeacher['class']);                        
                        
                        $cnt = Yii::$app->db->createCommand('SELECT COUNT(id) FROM class_subject 
                                                                            WHERE subject = "'.$itemMultiTeacher['subject'].'"
                                                                            AND class = "'.$currentClass.'";')->queryScalar();

                        if($cnt > 1){
                            for($i = $cnt; $i <= $itemMultiTeacher['t3']; $i++){
                                Yii::$app->db->createCommand("INSERT INTO `class_subject` 
                                            (`id`, `class`, `subject`, `group`, `hours`, `teacher`, `classroom`, `updated_at`, `created_at`) 
                                            SELECT concat(RIGHT(UNIX_TIMESTAMP(),5), '".uniqid()."' , school_class.id, temp_subjectPerYear.subject), 
                                                    school_class.id, 
                                                    temp_subjectPerYear.subject, 
                                                    '', 
                                                    0, 
                                                    '?', 
                                                    '',
                                                    UNIX_TIMESTAMP(), 
                                                    UNIX_TIMESTAMP()  
                                                FROM temp_subjectPerYear
                                                JOIN school_class ON (concat(left(temp_subjectPerYear.class,1) ,SUBSTRING(temp_subjectPerYear.class,3)) = concat(LEFT(school_class.id, 1),SUBSTRING(school_class.id,3)))
                                                WHERE temp_subjectPerYear.subject = '".$itemMultiTeacher['subject']."'
                                                AND temp_subjectPerYear.class = '".$itemMultiTeacher['class']."'
                                            ")->execute();
                            }
                        }
                    }                    
                }

                */

                
                $this->SetNumberOfTeachers();

                // Update Stundenausmaß (Input aus dem Vorjahr)
                //$this->actionUpdateHours();
    }

    public function actionUpdateHours(){
        $arrInputHourSum = Yii::$app->db->createCommand("SELECT * from temp_subjectPerYear;")->queryAll();

        foreach($arrInputHourSum as $item){
            $updatQuery = "";
            if(substr($item['class'], 0, 1) == "1" ||
                $item['class'] == "2AAME" ||
                $item['class'] == "3AKME"){
                // 1. Klassen höhere Abteilung
                $updatQuery = "UPDATE class_subject set hours = " . $item['t4'] . " 
                                    WHERE subject = '" . $item['subject'] . "'
                                        AND ((class = '".substr($item['class'], 0, 1)."A".substr($item['class'], 2)."') OR (class = '".substr($item['class'], 0, 1)."B".substr($item['class'], 2)."') OR (class = '".substr($item['class'], 0, 1)."C".substr($item['class'], 2)."'));";
                //echo $item['subject'] . " - " . $item['t4']. " (".$updatQuery.") <br />";
                
                if(!empty($updatQuery))
                    Yii::$app->db->createCommand($updatQuery)->execute();
                
            } else {
                $hourDiff = 0;
                // get last years hours
                $arrClassSub = ClassSubject::find()
                                    ->andFilterWhere(['subject' => $item["subject"]])
                                    ->andWhere("`class` IN ('" . substr($item['class'], 0, 1)."A".substr($item['class'], 2) . "', '" . substr($item['class'], 0, 1)."B".substr($item['class'], 2) . "', '" . substr($item['class'], 0, 1)."C".substr($item['class'], 2) . "')")
                                    ->All();

                foreach($arrClassSub as $lastYearItem){
                    $hourDiff = $item['t4'] - $lastYearItem->hours;
                    if($hourDiff != 0){
                        $updatQuery = "INSERT INTO `class_subject` (`id`, `class`, `subject`, `group`, `hours`, `teacher`, `classroom`, `updated_at`, `created_at`) 
                                            VALUES
                                            ('" . uniqid() . "', 
                                                    '" . $lastYearItem->class . "',  
                                                    '" . $lastYearItem->subject . "', 
                                                    '', 
                                                    " . $hourDiff . ", 
                                                    '?', 
                                                    '',
                                                    UNIX_TIMESTAMP(), 
                                                    UNIX_TIMESTAMP());";
    
    
                        //echo $item['subject'] . " - " . $item['t4']. " (".$updatQuery.") <br />";
                        
                        if(!empty($updatQuery))
                            Yii::$app->db->createCommand($updatQuery)->execute();
                        
                    }     
                }                         
            }            
        }
    }

    private function SetNumberOfTeachers(){
        /*
            1. Anzahl der Fächer suchen, die mehrere Lehrer haben
            2. Prüfen ob es in diesem FAch schon genügend einträge gibt
            3.1 korrekte Anzahl -> nichts machen
            3.2 zu wenige -> Platzhalter hinzufügen
            3.3 zu viele -> negativstunden angeben
        */

        $arrMultipleTeachers =  Yii::$app->db->createCommand("SELECT *
                                                                        FROM temp_subjectPerYear
                                                                        WHERE t3 > 1")->queryAll();

        foreach($arrMultipleTeachers as $itemMultiTeacher){
            // check current number of items for class and subject
            $klassenzug = ["A", "B", "C"];

            foreach ($klassenzug as $itemKlassenzug) {
                $currentClass = str_replace("x", $itemKlassenzug, $itemMultiTeacher['class']);   
                
                $currentEntries = Yii::$app->db->createCommand("SELECT count(*)
                                                                FROM class_subject 
                                                                WHERE `subject` = '" . $itemMultiTeacher['subject'] . "' 
                                                                AND `class` ='" . $currentClass . "';")->queryScalar();

                //echo "<br />Anzahl für " . $currentClass . " - " . $itemMultiTeacher['subject'] . " : " . $currentEntries;

                if($currentEntries > 0){
                    // only proceed if an entry exists
                    if($currentEntries < $itemMultiTeacher['t3']){
                        //echo "zu wenige einträge " . $currentEntries . " zu " . $itemMultiTeacher['t3'];
                        for($i = $currentEntries; $i < $itemMultiTeacher['t3']; $i++){
                            $addEntriesQuery = "INSERT INTO `class_subject` (`id`, `class`, `subject`, `group`, `hours`, `teacher`, `classroom`, `updated_at`, `created_at`) 
                                                VALUES
                                                ('" . uniqid() . "-" . $i . "', 
                                                        '" . $currentClass . "',  
                                                        '" . $itemMultiTeacher['subject'] . "', 
                                                        '', 
                                                        0, 
                                                        '?', 
                                                        '',
                                                        UNIX_TIMESTAMP(), 
                                                        UNIX_TIMESTAMP());";

                            //echo "<br />" . $addEntriesQuery;

                            Yii::$app->db->createCommand($addEntriesQuery)->execute();
                        }
                    } else if($currentEntries > $itemMultiTeacher['t3']){
                        for($i = $currentEntries; $i > $itemMultiTeacher['t3']; $i--){
                            $addEntriesQuery = "INSERT INTO `class_subject` (`id`, `class`, `subject`, `group`, `hours`, `teacher`, `classroom`, `updated_at`, `created_at`) 
                                                VALUES
                                                ('" . uniqid() . "-" . $i . "', 
                                                        '" . $currentClass . "',  
                                                        '" . $itemMultiTeacher['subject'] . "', 
                                                        '', 
                                                        -1, 
                                                        '?', 
                                                        '',
                                                        UNIX_TIMESTAMP(), 
                                                        UNIX_TIMESTAMP());";

                            //echo "<br />" . $addEntriesQuery;

                            Yii::$app->db->createCommand($addEntriesQuery)->execute();
                        }
                    }

                }
            }
        }
        echo "<br /> - geänderte Anzahl der Lehrer aus dem Vorjahr eintragen.";
    }
}