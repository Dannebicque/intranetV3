<?php
/*
 * Copyright (c) 2026. | David Annebicque | IUT de Troyes  - All Rights Reserved
 * @file /Users/davidannebicque/Sites/intranetV3/src/Classes/Celcat/MyCelcat.php
 * @author davidannebicque
 * @project intranetV3
 * @lastUpdate 10/12/2026 09:17
 */

namespace App\Classes\Celcat;

use App\Classes\Edt\EdtManager;
use App\Classes\EduSign\Events\EduSignEvent;
use App\Classes\GetSemestreFromGroupe;
use App\Classes\Matieres\TypeMatiereManager;
use App\Components\Logger\LogHelper;
use App\Entity\AnneeUniversitaire;
use App\Entity\Calendrier;
use App\Entity\Diplome;
use App\Entity\EdtCelcat;
use App\Entity\Semestre;
use App\Repository\CalendrierRepository;
use App\Repository\DiplomeRepository;
use App\Repository\EdtCelcatRepository;
use App\Repository\GroupeRepository;
use App\Repository\PersonnelRepository;
use App\Repository\SemestreRepository;
use App\Utils\Tools;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function array_key_exists;

class MyCelcat
{
    protected array $tSemestres;
    protected array $tGroupes;
    protected array $tPersonnels;
    protected array $tCalendrier;
    protected array $tMatieres;
    private mixed $conn;
    private ?string $cleApi;

    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LogHelper                $log,
        private readonly EdtCelcatRepository      $edtCelcatRepository,
        private readonly TypeMatiereManager       $typeMatiereManager,
        private readonly DiplomeRepository        $diplomeRepository,
        private readonly PersonnelRepository      $personnelRepository,
        private readonly EntityManagerInterface   $entityManger,
        private readonly ParameterBagInterface    $parameterBag,
        private readonly GroupeRepository         $groupeRepository,
        private readonly CalendrierRepository     $calendrierRepository,
        private readonly SemestreRepository $semestreRepository,
        private readonly EdtManager $edtManager
    )
    {

    }

    private function connect(): void
    {
        $this->conn = odbc_connect('MSSQLSRV', $this->parameterBag->get('MSSQL_USER'),
            $this->parameterBag->get('MSSQL_PASS'));
    }

    /**
     * @throws Exception
     */
    public function getCalendar(AnneeUniversitaire $anneeUniversitaire): void
    {
        $this->connect();

        $queryCelcat = 'SELECT * FROM CT_WEEK_CONFIG ORDER BY week_no';
        $resultCelcat = odbc_exec($this->conn, $queryCelcat);

        while (odbc_fetch_row($resultCelcat)) {
            $date = odbc_result($resultCelcat, 'week_date');
            $cal = new Calendrier();
            $cal->setAnneeUniversitaire($anneeUniversitaire);
            $cal->setSemaineFormation((int)odbc_result($resultCelcat, 'week_no'));

            $td = explode(' ', $date);

            /** @var CarbonInterface $objDate */
            $objDate = Tools::convertDateToObject($td[0]);
            $cal->setDateLundi($objDate);
            $cal->setSemaineReelle($objDate->weekOfYear);
            $this->entityManger->persist($cal);
        }
        $this->entityManger->flush();
    }

    public function getDiplomes(): array
    {
        $this->connect();
        $query = 'SELECT * FROM CT_DEPT';
        $results = odbc_exec($this->conn, $query);

        $departements = [];
        while (odbc_fetch_array($results)) {
            $dept = [];
            $dept['nom'] = odbc_result($results, 'name');
            $dept['code'] = odbc_result($results, 'dept_id');
            $departements[] = $dept;
        }

        return $departements;
    }

    /**
     * @throws Exception
     */
    public function getEvents(
        int $codeCelcatDepartement,
        ?AnneeUniversitaire $anneeUniversitaire
    ): void
    {
        $diplome = $this->diplomeRepository->findOneBy(['codeCelcatDepartement' => $codeCelcatDepartement]);

        $this->log->addItem('Récupération des données pour le département ' . $codeCelcatDepartement, 'info');
        if (null !== $anneeUniversitaire && null !== $diplome) {
            $this->getData($anneeUniversitaire);
            $this->addEvents($codeCelcatDepartement, $diplome, $anneeUniversitaire);
        }
        $this->log->addItem('Fin de la récupération des données pour le département ' . $codeCelcatDepartement, 'info');
        $this->log->writeLogsToFile('synchro-celcat-' . $codeCelcatDepartement . '.log', true, 'celcat');


    }

    /**
     * @throws Exception
     */
    public function addEvents(int $codeCelcat, Diplome $diplome, AnneeUniversitaire $anneeUniversitaire): void
    {
        set_time_limit(0);

        $this->connect();

        $departement = $diplome->getDepartement();

        if (null !== $departement) {
            $this->log->addItem('Récupération des données pour le département ' . $departement->getLibelle(), 'info');


            $this->tMatieres = $this->typeMatiereManager->tableauMatieresCodeApogee($departement);
            $this->tGroupes = $this->groupeRepository->tableauGroupesCodeApogee($departement);
            // SELECT CT_EVENT.event_id, CT_EVENT.day_of_week, CT_EVENT.start_time, CT_EVENT.end_time, CT_EVENT.weeks, CT_EVENT_CAT.name, CT_VIEW_EVENT_MODULE001.resourcecode, CT_VIEW_EVENT_MODULE001.resourcename, CT_VIEW_EVENT_STAFF001.resourcecode, CT_VIEW_EVENT_STAFF001.resourcename, CT_VIEW_EVENT_ROOM001.resourcecode, CT_VIEW_EVENT_ROOM001.resourcename, CT_VIEW_EVENT_GROUP001.resourcecode, CT_VIEW_EVENT_GROUP001.resourcename, CT_EVENT.date_change, CT_VIEW_EVENT_ROOM001.resourceweeks FROM CT_EVENT INNER JOIN CT_EVENT_CAT ON CT_EVENT_CAT.event_cat_id = CT_EVENT.event_cat_id LEFT JOIN CT_VIEW_EVENT_STAFF001 ON CT_VIEW_EVENT_STAFF001.eid=CT_EVENT.event_id INNER JOIN CT_VIEW_EVENT_GROUP001 ON CT_VIEW_EVENT_GROUP001.eid=CT_EVENT.event_id INNER JOIN CT_VIEW_EVENT_MODULE001 ON CT_VIEW_EVENT_MODULE001.eid=CT_EVENT.event_id INNER JOIN CT_VIEW_EVENT_ROOM001 ON CT_VIEW_EVENT_ROOM001.eid=CT_EVENT.event_id WHERE CT_EVENT.day_of_week=2 AND dept_id=894 AND CT_VIEW_EVENT_MODULE001.resourcename LIKE 'JR513%' ORDER BY CT_EVENT.date_change DESC, CT_EVENT.event_id DESC

            $query = 'SELECT CT_EVENT.event_id, CT_EVENT.day_of_week, CT_EVENT.start_time, CT_EVENT.end_time, CT_EVENT.weeks, CT_EVENT_CAT.name, CT_VIEW_EVENT_MODULE001.resourcecode, CT_VIEW_EVENT_MODULE001.resourcename, CT_VIEW_EVENT_STAFF001.resourcecode, CT_VIEW_EVENT_STAFF001.resourcename, CT_VIEW_EVENT_ROOM001.resourcecode, CT_VIEW_EVENT_ROOM001.resourcename, CT_VIEW_EVENT_GROUP001.resourcecode, CT_VIEW_EVENT_GROUP001.resourcename, CT_EVENT.date_change, CT_VIEW_EVENT_ROOM001.resourceweeks, CT_EVENT.notes FROM CT_EVENT INNER JOIN CT_EVENT_CAT ON CT_EVENT_CAT.event_cat_id = CT_EVENT.event_cat_id LEFT JOIN CT_VIEW_EVENT_STAFF001 ON CT_VIEW_EVENT_STAFF001.eid=CT_EVENT.event_id INNER JOIN CT_VIEW_EVENT_GROUP001 ON CT_VIEW_EVENT_GROUP001.eid=CT_EVENT.event_id LEFT JOIN CT_VIEW_EVENT_MODULE001 ON CT_VIEW_EVENT_MODULE001.eid=CT_EVENT.event_id LEFT JOIN CT_VIEW_EVENT_ROOM001 ON CT_VIEW_EVENT_ROOM001.eid=CT_EVENT.event_id WHERE dept_id=' . $codeCelcat . ' ORDER BY CT_EVENT.date_change DESC, CT_EVENT.event_id DESC';

            $resultCelcat = odbc_exec($this->conn, $query);

            $resultIntranet = $this->edtCelcatRepository->findBy(['anneeUniversitaire' => $anneeUniversitaire->getId(), 'departementId' => $codeCelcat]);

            $celcatIndex = [];
            while (odbc_fetch_row($resultCelcat)) {
                $eventId = odbc_result($resultCelcat, 1);
                $events = $this->transformeCelcatToDto($resultCelcat, $anneeUniversitaire, $diplome);
                if (!array_key_exists($eventId, $celcatIndex)) {
                    $celcatIndex[$eventId] = $events;
                } else {
                    $celcatIndex[$eventId] = array_merge($celcatIndex[$eventId], $events);
                }
            }

            $intranetIndex = [];
            foreach ($resultIntranet as $row) {
                if (!array_key_exists($row->getEventId(), $intranetIndex)) {
                    $intranetIndex[$row->getEventId()] = [];
                }

                $intranetIndex[$row->getEventId()][$row->getUniqueId()] = $row;
            }

            try {
                foreach ($celcatIndex as $id => $row) {
                    if (isset($intranetIndex[$id])) {
                        // Mise à jour des données existantes
                        //compare les dates de mise à jour
                        foreach ($row as $r) {
                            if (array_key_exists($r->getUniqueId(), $intranetIndex[$id])) {
                                if ($r->getUpdateEvent()->greaterThan($intranetIndex[$id][$r->getUniqueId()]->getUpdateEvent()) || $intranetIndex[$id][$r->getUniqueId()]->getGroupe() === null || $intranetIndex[$id][$r->getUniqueId()]->getIdMatiere() === null || $intranetIndex[$id][$r->getUniqueId()]->getPersonnel() === null || $intranetIndex[$id][$r->getUniqueId()]->getType() !== $r->getType()) {
                                    $this->updateEvent($intranetIndex[$id][$r->getUniqueId()], $r);
                                }
                            } else {
                                // Insertion des nouvelles données
                                $this->createEvent($r);
                            }
                        }
                    } else {
                        // Insertion des nouvelles données
                        foreach ($row as $r) {
                            $this->createEvent($r);
                        }
                    }
                }

                // Suppression des données inexistantes
                foreach ($intranetIndex as $id => $row) {
                    foreach ($row as $r) {
                        if (!array_key_exists($id, $celcatIndex)) {
                            $this->deleteEvent($r);
                        }
                        elseif ($celcatIndex[$id] && !array_key_exists($r->getUniqueId(), $celcatIndex[$id])) {
                            $this->deleteEvent($r);
                        }
                    }
                }
            } catch (Exception $e) {
                // Annulation de la transaction en cas d'erreur
                throw $e;
            }

            $this->entityManger->flush();
            $this->log->addItem('Fin de la récupération des données pour le département ' . $departement->getLibelle(), 'info');
        } else {
            $this->log->addItem('Département non trouvé', 'error');
        }

        $this->log->writeLogsToFile('synchro-celcat-' . $departement->getLibelle() . '-' . $codeCelcat . '.log', true, 'celcat');

    }

    public function updateGroupeBySemestre(
        Semestre $semestre,
        array $groupes,
        array $etudiants
    ): void
    {
        $this->connect();
        $query = 'SELECT CT_GROUP.unique_name, CT_STUDENT.unique_name FROM CT_GROUP_STUDENT
                    INNER JOIN CT_GROUP ON CT_GROUP.group_id=CT_GROUP_STUDENT.group_id
                    INNER JOIN CT_STUDENT ON CT_STUDENT.student_id=CT_GROUP_STUDENT.student_id WHERE CT_GROUP.dept_id=' . $semestre->getDiplome()->getCodeCelcatDepartement();

        $result = odbc_exec($this->conn, $query);

        while (odbc_fetch_row($result)) {
            $gr = odbc_result($result, 1);
            $etu = odbc_result($result, 2);

            if (array_key_exists($etu, $etudiants) && array_key_exists($gr, $groupes)) {
                $etudiants[$etu]->addGroupe($groupes[$gr]);
                $groupes[$gr]->addEtudiant($etudiants[$etu]);
            }
        }
        $this->entityManger->flush();
    }

    /**
     * @throws Exception
     */
    private function createEvent(
        EdtCelcat $event
    ): void
    {
        try {
            $this->log->addItem('Création de l\'événement ' . $event->getId(), 'info');
            $this->entityManger->persist($event);
            $this->entityManger->flush();
            //éventuellement envoyer dans EduSign ? ou laisser le script quotidien

            if ($event->getIdEduSign() === null && ($event->getDateCours()->greaterThan(Carbon::now()) && $event->getDateCours()->lessThan(Carbon::now()->nextWeekendDay())) && $event->getSemestre() !== null && $event->getSemestre()->getDiplome()->getKeyEduSign() !== null ) {
                $this->log->addItem('Mise à jour de l\'événement edusign', 'info');
                $intranetEvt = $this->edtManager->getEventNew('celcat_' . $event->getId());

                $eduEvent = new EduSignEvent(null, $intranetEvt, $event->getSemestre()->getDiplome()->getKeyEduSign());
                $this->eventDispatcher->dispatch($eduEvent, EduSignEvent::EDUSIGN_CREATE_COURSE);
            }

            // éventuellement optionnel le flush pour faire un lot
        } catch (Exception $e) {
            throw $e;
        }
    }

    public function getData(AnneeUniversitaire $anneeUniversitaire): void
    {
        $calendriers = $this->calendrierRepository->findBy(['anneeUniversitaire' => $anneeUniversitaire->getId()]);
        $this->tCalendrier = [];
        foreach ($calendriers as $calendrier) {
            $this->tCalendrier[$calendrier->getSemaineFormation()] = $calendrier->getDateLundi();
        }

        $personnels = $this->personnelRepository->findAll();
        $this->tPersonnels = [];
        foreach ($personnels as $personnel) {
            $this->tPersonnels[$personnel->getNumeroHarpege()] = $personnel;
        }

        $groupes = $this->groupeRepository->findAll();
        $this->tSemestres = [];
        foreach ($groupes as $groupe) {
            $this->tSemestres[$groupe->getCodeApogee()] = GetSemestreFromGroupe::getSemestreFromGroupe($groupe);
        }
    }

    private function deleteEvent(EdtCelcat $intranet)
    {
        //suppression de l'event dans la BDD Intranet
        $this->log->addItem('Suppression de l\'événement ' . $intranet->getId(), 'info');

        $this->entityManger->remove($intranet);

        // suppression du cours dans EduSign
        if ($intranet->getIdEduSign() !== null && $intranet->getDateCours()->greaterThan(Carbon::now()) && $intranet->getSemestre() !== null && $intranet->getSemestre()->getDiplome()->getKeyEduSign() !== null ) {
            $this->log->addItem('Mise à jour de l\'événement edusign', 'info');
            $intranetEvt = $this->edtManager->getEventNew('celcat_' . $intranet->getId());

            $eduEvent = new EduSignEvent(null, $intranetEvt, $intranet->getSemestre()->getDiplome()->getKeyEduSign());
            $this->eventDispatcher->dispatch($eduEvent, EduSignEvent::EDUSIGN_DELETE_COURSE);
        }
    }

    private function updateEvent(EdtCelcat $intranet, EdtCelcat $celcat): void
    {
        $this->log->addItem('Mise à jour de l\'événement ' . $intranet->getId(), 'info');
        // Mise à jour des données existantes de $intranet avec celles de $celcat

        $intranet->setJour($celcat->getJour());
        $intranet->setDebut($celcat->getDebut());
        $intranet->setFin($celcat->getFin());
        $intranet->setSemaineFormation($celcat->getSemaineFormation());
        $intranet->setType($celcat->getType());
        $intranet->setCodeModule($celcat->getCodeModule());
        $intranet->setLibModule($celcat->getLibModule());
        $intranet->setTypeMatiere($celcat->getTypeMatiere());
        $intranet->setIdMatiere($celcat->getIdMatiere());
        $intranet->setCodePersonnel($celcat->getCodePersonnel());
        $intranet->setLibPersonnel($celcat->getLibPersonnel());
        $intranet->setPersonnel($celcat->getPersonnel());
        $intranet->setDepartementId($celcat->getDepartementId());
        $intranet->setCodeGroupe($celcat->getCodeGroupe());
        $intranet->setLibGroupe($celcat->getLibGroupe());
        $intranet->setCodeSalle($celcat->getCodeSalle());
        $intranet->setLibSalle($celcat->getLibSalle());
        $intranet->setDateCours($celcat->getDateCours());
        $intranet->setSemestre($celcat->getSemestre());
        $intranet->setUpdateEvent($celcat->getUpdateEvent());
        $intranet->setGroupe($celcat->getGroupe());

        $this->entityManger->detach($celcat);
        $this->entityManger->flush(); //todo: éventuellement envoyer dans EduSign uniquement si date > datejour
        // éventuellement optionnel le flush pour faire un lot

        if ($intranet->getIdEduSign() !== null && $intranet->getDateCours()->greaterThan(Carbon::now()) && $intranet->getSemestre() !== null && $intranet->getSemestre()->getDiplome()->getKeyEduSign() !== null ) {
            $this->log->addItem('Mise à jour de l\'événement edusign', 'info');
            $intranetEvt = $this->edtManager->getEventNew('celcat_' . $intranet->getId());

            $eduEvent = new EduSignEvent(null, $intranetEvt, $intranet->getSemestre()->getDiplome()->getKeyEduSign());
            $this->eventDispatcher->dispatch($eduEvent, EduSignEvent::EDUSIGN_UPDATE_COURSE);
        }

        $this->log->addItem('Mise à jour de l\'événement ' . $intranet->getId() . ' avec l\évenement Celcat ' . $celcat->getUniqueId(), 'info');
    }

    private function transformeCelcatToDto($resultCelcat, AnneeUniversitaire $anneeUniversitaire, Diplome $diplome): array
    {
        $eventId = odbc_result($resultCelcat, 1);
        $debut = explode(' ', (string)odbc_result($resultCelcat, 3));
        $fin = explode(' ', (string)odbc_result($resultCelcat, 4));
        $type = mb_substr(odbc_result($resultCelcat, 6), 1, -1);

        $semaines = odbc_result($resultCelcat, 16) ?? odbc_result($resultCelcat, 5);

        $lg = mb_strlen($semaines);
        $tEvents = [];

        for ($i = 0; $i < $lg; ++$i) {
            if ('Y' === $semaines[$i] || 'y' === $semaines[$i]) {

                $semaine = $i;
                $jour = odbc_result($resultCelcat, 2);
                $codeGroupe = odbc_result($resultCelcat, 13);
                $event = new EdtCelcat();
                $event->setAnneeUniversitaire($anneeUniversitaire);
                $event->setEventId($eventId);
                $event->setJour((int)$jour);
                $event->setDebut(Tools::convertTimeToObject($debut[1]));
                $event->setFin(Tools::convertTimeToObject($fin[1]));
                $event->setSemaineFormation($semaine);

                $codeModule = odbc_result($resultCelcat, 7);
                $libModule = odbc_result($resultCelcat, 8);

                $event->setCodeGroupe($codeGroupe);
                $event->setLibGroupe(utf8_encode(odbc_result($resultCelcat, 14)));

                if (array_key_exists($codeGroupe, $this->tGroupes)) {
                    $event->setGroupe($this->tGroupes[$codeGroupe]);
                }

                if ($codeModule === null || $codeModule === '') {
                    // non cours
                    $notes = odbc_result($resultCelcat, 17);
                    $event->setCodeModule($eventId);
                    $event->setLibModule(odbc_result($resultCelcat, 6) . ' ' . $notes);

                    $event->setType($this->resolveTypeEvent($type, $codeGroupe, $event->getLibGroupe(), true));
                } else {
                    $event->setCodeModule($codeModule);
                    $event->setLibModule($libModule);
                    $event->setType($this->resolveTypeEvent($type, $codeGroupe, $event->getLibGroupe(), false));
                }

                if (array_key_exists($event->getCodeModule(), $this->tMatieres)) {
                    $event->setTypeMatiere($this->tMatieres[$event->getCodeModule()]->typeMatiere);
                    $event->setIdMatiere($this->tMatieres[$event->getCodeModule()]->id);
                }

                $codePersonnel = odbc_result($resultCelcat, 9);
                $event->setCodePersonnel($codePersonnel);
                if ($codePersonnel !== null && $codePersonnel !== '' && array_key_exists($event->getCodePersonnel(), $this->tPersonnels)) {
                    $event->setPersonnel($this->tPersonnels[$event->getCodePersonnel()]);
                    $event->setLibPersonnel(utf8_encode(odbc_result($resultCelcat, 10)));
                } else {
                    $event->setPersonnel(null);
                    $event->setCodePersonnel('-');
                    $event->setLibPersonnel('-');
                }

                $event->setDepartementId($diplome->getCodeCelcatDepartement());


                $event->setCodeSalle(odbc_result($resultCelcat, 11));
                $event->setLibSalle(utf8_encode(odbc_result($resultCelcat, 12)));
                $event->setDateCours($this->tCalendrier[$semaine]->addDays((int)$jour));
                $event->setSemestre($this->tSemestres[$codeGroupe] ?? null);
                $dt = explode(' ', (string)odbc_result($resultCelcat, 15));
                $event->setUpdateEvent(Tools::convertDateHeureToObject($dt[0], $dt[1]));

                $tEvents[$event->getUniqueId()] = $event;
            }
        }

        return $tEvents;
    }

    private function resolveTypeEvent(string $type, ?string $codeGroupe, ?string $libGroupe, bool $isNonCours): string
    {
        $typeEvent = strtoupper(trim(utf8_encode($type)));
        $typeGroupeValue = null !== $codeGroupe && array_key_exists($codeGroupe, $this->tGroupes)
            ? $this->tGroupes[$codeGroupe]->getTypeGroupe()?->getType()?->value
            : null;
        $typeGroupeValue = is_string($typeGroupeValue) ? strtoupper(trim($typeGroupeValue)) : '';

        if ('PROJET' === $typeEvent) {
            $baseType = in_array($typeGroupeValue, ['CM', 'TD', 'TP'], true) ? $typeGroupeValue : null;
            if (null === $baseType && 1 === preg_match('/\b(CM|TD|TP)\b/i', (string)$libGroupe, $matches)) {
                $baseType = strtoupper($matches[1]);
            }

            return 'PT' . ($baseType ?? 'CM');
        }

        if ($isNonCours) {
            return in_array($typeGroupeValue, ['CM', 'TD', 'TP'], true) ? $typeGroupeValue : 'CM';
        }

        if (!in_array($typeEvent, ['CM', 'TD', 'TP'], true)) {
            if (in_array($typeGroupeValue, ['CM', 'TD', 'TP'], true)) {
                return $typeGroupeValue;
            }
            if (1 === preg_match('/\b(CM|TD|TP)\b/i', (string)$libGroupe, $matches)) {
                // ex : "BUT MMI S5 TD AB - 2024"
                return strtoupper($matches[1]);
            }
        }

        return $typeEvent;
    }
}
