<script lang="tsx">
import { defineComponent, ref, watch, watchEffect, type PropType } from "vue";
import OrganizationChart from "./OrganizationChart.vue";
import { router } from "@inertiajs/vue3";
const useState = (initial: any) => {
  const state = ref(typeof initial === "function" ? initial() : initial);
  const setState = (next: any) => {
    state.value = typeof next === "function" ? next(state.value) : next;
  };
  return [state, setState] as const;
};

const useEffect = (effect: any) => {
  watchEffect((onCleanup) => {
    const cleanup = effect();
    if (typeof cleanup === "function") onCleanup(cleanup);
  });
};

interface AdminOrgStructureProps {academicDepts: string[];setAcademicDepts: any;supportDepts: string[];supportPositionGroups: Record<string, string[]>;setSupportPositionGroups: any;adminDepts: string[];setAdminDepts: any;supportOrg: any;setSupportOrg: any;users: any[];academicPos: string[];setAcademicPos: any;supportPos: string[];setSupportPos: any;adminPos: string[];setAdminPos: any;jobFamiliesByWorkline: Record<string, Record<string, string[]>>;setJobFamiliesByWorkline: any;levelsByWorkline: Record<string, string[]>;setLevelsByWorkline: any;levelExpectationsByWorkline: Record<string, Record<string, number | null>>;setLevelExpectationsByWorkline: any;
  positionTitles: any[];
  setPositionTitles: any;
  academicRank: string[];
  setAcademicRank: any;
  supportRank: string[];
  setSupportRank: any;
  worklines: string[];
  setWorklines: any;
  competencyTypes: any[];
  setCompetencyTypes: any;
}

const AdminOrgStructure = defineComponent({ name: "AdminOrgStructure", props: ["organizationWorklines", "organizationChart", "academicDepts", "setAcademicDepts", "supportDepts", "supportPositionGroups", "setSupportPositionGroups", "adminDepts", "setAdminDepts", "supportOrg", "setSupportOrg", "users", "academicPos", "setAcademicPos", "supportPos", "setSupportPos", "adminPos", "setAdminPos", "jobFamiliesByWorkline", "setJobFamiliesByWorkline", "levelsByWorkline", "setLevelsByWorkline", "levelExpectationsByWorkline", "setLevelExpectationsByWorkline", "positionTitles", "setPositionTitles", "academicRank", "setAcademicRank", "supportRank", "setSupportRank", "worklines", "setWorklines", "competencyTypes", "setCompetencyTypes"], setup(__props) {const {
      setAcademicDepts,
      setSupportPositionGroups,
      setAdminDepts,
      supportOrg: initialSupportOrg, setSupportOrg,
      users,
      setAcademicPos,
      supportPos, setSupportPos,
      setAdminPos,
      setJobFamiliesByWorkline,
      setLevelsByWorkline,
      setLevelExpectationsByWorkline,
      setPositionTitles,
      setAcademicRank,
      setSupportRank,
      setWorklines,
      setCompetencyTypes
    } = __props as any;
    let academicDepts = [...((__props as any).academicDepts || [])];
    let supportDepts = [...((__props as any).supportDepts || [])];
    let supportPositionGroups = { ...((( __props as any).supportPositionGroups) || {}) };
    let supportOrg = { ...((initialSupportOrg as any) || {}) };
    let adminDepts = [...((__props as any).adminDepts || [])];
    let academicPos = [...((__props as any).academicPos || [])];
    let adminPos = [...((__props as any).adminPos || [])];
    let jobFamiliesByWorkline = { ...((( __props as any).jobFamiliesByWorkline) || {}) };
    let levelsByWorkline = { ...((( __props as any).levelsByWorkline) || {}) };
    let levelExpectationsByWorkline = { ...((( __props as any).levelExpectationsByWorkline) || {}) };
    const positionTitles = ref<any[]>([...((( __props as any).positionTitles) || [])]);
    let worklines = [...((__props as any).worklines || [])];
    const POSITION_PREVIEW_LIMIT = 4;
    const SUPPORT_GROUP_PREVIEW_LIMIT = 4;
    const competencyTypeList = ref<any[]>([...((__props as any).competencyTypes || [])]);
    const [activeTab, setActiveTab] = useState("chart");
    const [activeLevelWorkline, setActiveLevelWorkline] = useState("");
    const presetSources = ref<string[]>([]);
    const presetSaving = ref(false);
    const presetError = ref("");
    const [editingItem, setEditingId] = useState<any>(null);
    const [newValue, setNewValue] = useState("");
    const [editExpectedLevel, setEditExpectedLevel] = useState("1");
    const [editFullName, setEditFullName] = useState("");
    const [editDesc, setEditDesc] = useState("");
    const [newSupportWorkNames, setNewSupportWorkNames] = useState<Record<string, string>>({});
    const [newSupportUnitNames, setNewSupportUnitNames] = useState<Record<string, string>>({});
    const [activeInlineAdd, setActiveInlineAdd] = useState("");
    const [showAddModal, setShowAddModal] = useState(false);
    const [isSavingAddItem, setIsSavingAddItem] = useState(false);
    const [deletingPositionName, setDeletingPositionName] = useState("");
    const [expandedSupportGroups, setExpandedSupportGroups] = useState<Record<string, boolean>>({});
    const [showAllSupportGroups, setShowAllSupportGroups] = useState(false);
    const [positionCatalogSearch, setPositionCatalogSearch] = useState("");
    const [positionCatalogWorkline, setPositionCatalogWorkline] = useState("all");
    const [positionCatalogSource, setPositionCatalogSource] = useState("all");
    const [positionCatalogUsage, setPositionCatalogUsage] = useState("all");
    const [addItemData, setAddItemData] = useState({
      category: "workline",
      type: "1",
      name: "",
      fullName: "",
      desc: "",
      expectedLevel: "1",
      worklineName: "",
      parent: "",
      grandparent: "",
      workName: "",
      unitName: "",
      existingPositions: [] as string[],
      worklineType: "support",
      worklineId: "",
      positionTitleIdForWorkline: "",
      positionTypeName: "",
      positionTitleId: ""
    });
    const [structureVersion, setStructureVersion] = useState(0);
    // Chart actions update Inertia props without remounting this catalog.
    watch(() => [__props.worklines, __props.jobFamiliesByWorkline, __props.supportOrg, __props.levelsByWorkline, __props.levelExpectationsByWorkline, __props.positionTitles, __props.academicDepts, __props.supportDepts, __props.supportPositionGroups, __props.adminDepts, __props.academicPos, __props.adminPos], () => {
      worklines = [...(__props.worklines || [])];
      jobFamiliesByWorkline = { ...(__props.jobFamiliesByWorkline || {}) };
      supportOrg = { ...(__props.supportOrg || {}) };
      levelsByWorkline = { ...(__props.levelsByWorkline || {}) };
      levelExpectationsByWorkline = { ...(__props.levelExpectationsByWorkline || {}) };
      positionTitles.value = [...(__props.positionTitles || [])];
      academicDepts = [...(__props.academicDepts || [])];
      supportDepts = [...(__props.supportDepts || [])];
      supportPositionGroups = { ...(__props.supportPositionGroups || {}) };
      adminDepts = [...(__props.adminDepts || [])];
      academicPos = [...(__props.academicPos || [])];
      adminPos = [...(__props.adminPos || [])];
      setStructureVersion((current: number) => current + 1);
    });
    const addNameInput = ref<HTMLInputElement | null>(null);
    const getCompetencyTypeCode = (item: any) => typeof item === "string" ? item : item?.code || item?.name || "";
    const getCompetencyTypeFullName = (item: any) => typeof item === "string" ? "" : item?.fullName || item?.label || "";
    const getCompetencyTypeDesc = (item: any) => typeof item === "string" ? "" : item?.desc || "";
    const getCompetencyTypeId = (item: any) => typeof item === "string" ? null : item?.id || null;
    useEffect(() => {
      competencyTypeList.value = [...((( __props as any).competencyTypes) || [])];
    }, [(__props as any).competencyTypes]);
    const applyCompetencyTypes = (next: any[]) => {
      competencyTypeList.value = [...next];
      setCompetencyTypes(next);
      setStructureVersion((current: number) => current + 1);
    };
    const syncCompetencyTypesFromPage = (responsePage: any) => {
      if (Array.isArray(responsePage.props.competencyTypes)) {
        applyCompetencyTypes(responsePage.props.competencyTypes);
      }
    };
    const applyWorklines = (nextWorklines: string[]) => {
      worklines = [...nextWorklines];
      setWorklines([...nextWorklines]);
      setStructureVersion((current: number) => current + 1);
    };
    const normalizeWorklineName = (name = "") => String(name).replace(/^สายงาน\s*/, "").replace(/^สาย\s*/, "").trim();
    const worklineNameByKind = (kind: string, fallback: string) => {
      return worklines.find((name) => normalizeWorklineName(name) === kind) || fallback;
    };
    const supportWorklineName = () => worklineNameByKind("สนับสนุน", "สายสนับสนุน");
    const isWorklineKind = (user: any, kind: string) => normalizeWorklineName(user?.w || "") === kind;
    const supportOrgFromGroups = (groups: Record<string, string[]> = {}) => Object.fromEntries(
      Object.entries(groups || {}).map(([dept, works]) => [
        dept,
        (Array.isArray(works) ? works : []).map((work) => ({ work, units: [] }))
      ])
    );
    const applyJobFamiliesByWorkline = (nextGroups: Record<string, Record<string, string[]>>) => {
      jobFamiliesByWorkline = { ...nextGroups };
      academicDepts = Object.keys(jobFamiliesByWorkline["สายวิชาการ"] || jobFamiliesByWorkline["วิชาการ"] || {});
      adminDepts = Object.keys(jobFamiliesByWorkline["สายงานบริหาร"] || jobFamiliesByWorkline["สายบริหาร"] || {});
      const supportName = supportWorklineName();
      supportPositionGroups = jobFamiliesByWorkline[supportName] || jobFamiliesByWorkline["สายสนับสนุน"] || jobFamiliesByWorkline["สายงานสนับสนุน"] || jobFamiliesByWorkline["สนับสนุน"] || {};
      supportOrg = supportOrgFromGroups(supportPositionGroups);
      supportDepts = Object.keys(supportPositionGroups);
      setJobFamiliesByWorkline(jobFamiliesByWorkline);
      setAcademicDepts(academicDepts);
      setAdminDepts(adminDepts);
      setSupportPositionGroups(supportPositionGroups);
      setSupportOrg(supportOrg);
      setStructureVersion((current: number) => current + 1);
    };
    const applyLevelsByWorkline = (nextLevels: Record<string, string[]>) => {
      levelsByWorkline = { ...nextLevels };
      setLevelsByWorkline(levelsByWorkline);
      setAcademicRank(levelsByWorkline["สายวิชาการ"] || levelsByWorkline["วิชาการ"] || []);
      setSupportRank(levelsByWorkline[supportWorklineName()] || levelsByWorkline["สายสนับสนุน"] || levelsByWorkline["สายงานสนับสนุน"] || levelsByWorkline["สนับสนุน"] || []);
      setStructureVersion((current: number) => current + 1);
    };
    const applyLevelExpectationsByWorkline = (nextExpectations: Record<string, Record<string, number | null>>) => {
      levelExpectationsByWorkline = { ...nextExpectations };
      setLevelExpectationsByWorkline(levelExpectationsByWorkline);
      setStructureVersion((current: number) => current + 1);
    };
    const syncStructureFromPage = (responsePage: any) => {
      const props = responsePage?.props || {};

      if (Array.isArray(props.worklines)) {
        applyWorklines(props.worklines);
      }

      if (props.jobFamiliesByWorkline && typeof props.jobFamiliesByWorkline === "object") {
        applyJobFamiliesByWorkline(props.jobFamiliesByWorkline);
      }

      if (props.supportOrg && typeof props.supportOrg === "object") {
        supportOrg = { ...props.supportOrg };
        setSupportOrg(supportOrg);
        setStructureVersion((current: number) => current + 1);
      }

      if (props.levelsByWorkline && typeof props.levelsByWorkline === "object") {
        applyLevelsByWorkline(props.levelsByWorkline);
      }

      if (props.levelExpectationsByWorkline && typeof props.levelExpectationsByWorkline === "object") {
        applyLevelExpectationsByWorkline(props.levelExpectationsByWorkline);
      }

      if (Array.isArray(props.positionTitles)) {
        positionTitles.value = [...props.positionTitles];
        setPositionTitles(positionTitles.value);
      }

    };
    const showPersistError = (errors: any) => {
      const firstError = Object.values(errors || {})[0];
      alert(firstError || "ไม่สามารถบันทึกข้อมูลประเภทสมรรถนะได้");
    };
    const persistOptions = {
      preserveScroll: true,
      preserveState: true,
      onSuccess: syncCompetencyTypesFromPage,
      onError: showPersistError
    };
    const postStructure = (routeName: string, payload: any, onSuccess: () => void) => {
      router.post(route(routeName), payload, {
        ...persistOptions,
        onSuccess: (responsePage: any) => {
          onSuccess();
          syncStructureFromPage(responsePage);
        },
        onError: (errors: any) => {
          setIsSavingAddItem(false);
          showPersistError(errors);
        }
      });
    };
    const importLevelPresets = (worklineName: string) => {
      if (presetSaving.value || !presetSources.value.length) return;
      presetSaving.value = true;
      presetError.value = "";
      router.post(route("admin.structure.levels.import"), {
        workline_name: worklineName,
        source_workline_names: [...presetSources.value],
      }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: (page: any) => { syncStructureFromPage(page); presetSources.value = []; },
        onError: (errors: any) => { presetError.value = String(Object.values(errors)[0] || "ไม่สามารถเพิ่มระดับจากพรีเซตได้"); },
        onFinish: () => { presetSaving.value = false; },
      });
    };
    const putStructure = (routeName: string, payload: any, onSuccess: () => void) => {
      router.put(route(routeName), payload, {
        ...persistOptions,
        onSuccess: (responsePage: any) => {
          onSuccess();
          syncStructureFromPage(responsePage);
        },
        onError: (errors: any) => {setIsSavingAddItem(false); showPersistError(errors);}
      });
    };
    const deleteStructure = (routeName: string, payload: any, onSuccess: () => void) => {
      router.delete(route(routeName), {
        ...persistOptions,
        data: payload,
        onSuccess: (responsePage: any) => {
          onSuccess();
          syncStructureFromPage(responsePage);
        }
      });
    };
    const editCatalogPosition = (item: any) => {
      setAddItemData({category: "position-title-edit", name: item.name, positionTitleId: item.id});
      setShowAddModal(true);
    };
    const deleteCatalogPosition = (item: any) => {
      if (!window.confirm(`ยืนยันลบตำแหน่ง “${item.name}” จากรายการตำแหน่งทั้งหมด?\nลบได้เฉพาะตำแหน่งที่ไม่มีข้อมูลอ้างอิง`)) return;
      deleteStructure("admin.structure.position-titles.destroy", {position_title_id: item.id}, () => {});
    };
    const trashIcon = () => <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/></svg>;
    const removeWorklinePosition = (item: any) => {
      if (!window.confirm(`นำตำแหน่ง “${item.name}” ออกจากระดับสายงาน?\nตำแหน่งยังอยู่ในตำแหน่งทั้งหมด`)) return;
      deleteStructure("admin.structure.workline-positions.destroy", {position_title_id: item.id}, () => {});
    };
    const removeFamilyPosition = (workline: string, family: string, name: string) => {
      if (!window.confirm(`นำตำแหน่ง “${name}” ออกจาก ${family}?\nตำแหน่งยังอยู่ในตำแหน่งทั้งหมด`)) return;
      deleteStructure("admin.structure.positions.destroy", {workline_name: workline, job_family_name: family, name}, () => {});
    };
    const removePositionFromCurrentScope = (positionName: string) => {
      const scopeName = isFamilyPositionModal() ? `ภาควิชา/หน่วยงาน ${addItemData.value.parent}` : `หน่วย ${addItemData.value.unitName}`;
      if (!window.confirm(`ยืนยันนำตำแหน่ง “${positionName}” ออกจาก${scopeName}\n\nตำแหน่งจะยังอยู่ในรายการตำแหน่งทั้งหมด`)) return;

      setDeletingPositionName(positionName);
      const payload = isFamilyPositionModal()
        ? {
            workline_name: addItemData.value.worklineName,
            job_family_name: addItemData.value.parent,
            name: positionName
          }
        : {
            division_name: addItemData.value.grandparent,
            work_name: addItemData.value.workName,
            unit_name: addItemData.value.unitName,
            name: positionName
          };

      router.delete(route("admin.structure.positions.destroy"), {
        ...persistOptions,
        data: payload,
        onSuccess: (responsePage: any) => {
          const remainingPositions = (addItemData.value.existingPositions || []).filter((name: string) => name !== positionName);
          setAddItemData({ ...addItemData.value, existingPositions: remainingPositions });

          if (isFamilyPositionModal()) {
            const groups = groupMapForWorkline(addItemData.value.worklineName);
            setGroupMapForWorkline(addItemData.value.worklineName, {
              ...groups,
              [addItemData.value.parent]: (groups[addItemData.value.parent] || []).filter((name) => name !== positionName)
            });
          } else {
            supportOrg = {
              ...supportOrg,
              [addItemData.value.grandparent]: (supportOrg[addItemData.value.grandparent] || []).map((work: any) =>
                work.work !== addItemData.value.workName ? work : {
                  ...work,
                  units: (work.units || []).map((unit: any) =>
                    (typeof unit === "string" ? unit : unit.name) !== addItemData.value.unitName ? unit : {
                      ...unit,
                      positions: (unit.positions || []).filter((name: string) => name !== positionName)
                    }
                  )
                }
              )
            };
            setSupportOrg(supportOrg);
          }

          setDeletingPositionName("");
          syncStructureFromPage(responsePage);
        },
        onError: (errors: any) => {
          setDeletingPositionName("");
          showPersistError(errors);
        }
      });
    };
    const worklineNameFromType = (type: string) => {
      if (type === "1") return "สายวิชาการ";
      if (type === "2") return supportWorklineName();
      return "สายงานบริหาร";
    };
    const levelItemsForWorkline = (worklineName: string) => {
      const directLevels = levelsByWorkline?.[worklineName] || [];
      return Array.from(new Set(directLevels));
    };
    const expectedLevelForItem = (worklineName: string, levelName: string) => {
      const value = levelExpectationsByWorkline?.[worklineName]?.[levelName];
      return value === null || value === undefined ? "" : String(value);
    };
    const catalogWorklines = () => (__props as any).organizationWorklines || [];
    const worklinePositions = (name: string) => {
      const workline = catalogWorklines().find((item: any) => item.name === name);
      return positionTitles.value.filter((item: any) => workline && Number(item.worklineId) === Number(workline.id) && item.isWorklinePosition
        && Number(item.placementCount) === 0);
    };
    const catalogOptionsForAdd = () => {
      const name = addItemData.value.category === "support-unit-position" ? supportWorklineName() : addItemData.value.worklineName;
      const workline = catalogWorklines().find((item: any) => item.name === name);
      return positionTitles.value.filter((item: any) => workline && Number(item.worklineId) === Number(workline.id));
    };
    const filteredPositionTitles = () => {
      const keyword = positionCatalogSearch.value.trim().toLocaleLowerCase("th");

      return positionTitles.value.filter((item: any) => {
        const matchesSearch = !keyword || String(item.name || "").toLocaleLowerCase("th").includes(keyword);
        const matchesWorkline = positionCatalogWorkline.value === "all" || String(item.worklineId || "unbound") === positionCatalogWorkline.value;
        const matchesSource = positionCatalogSource.value === "all" ||
          (positionCatalogSource.value === "sso" ? item.source === "sso" : item.source !== "sso");
        const matchesUsage = positionCatalogUsage.value === "all" ||
          (positionCatalogUsage.value === "used" ? !item.isUnassigned : item.isUnassigned);

        return matchesSearch && matchesWorkline && matchesSource && matchesUsage;
      });
    };
    const levelNameCollator = new Intl.Collator("th", {
      numeric: true,
      sensitivity: "base",
    });
    const sortedLevelItemsForWorkline = (worklineName: string, levelNames: string[]) => {
      return [...levelNames].sort((first, second) => {
        const firstExpected = Number(expectedLevelForItem(worklineName, first) || 99);
        const secondExpected = Number(expectedLevelForItem(worklineName, second) || 99);

        if (firstExpected !== secondExpected) return firstExpected - secondExpected;
        return levelNameCollator.compare(first, second);
      });
    };
    const fallbackLevelsForWorkline = (worklineName: string) => {
      const groupMap = groupMapForWorkline(worklineName);
      return Array.from(new Set(Object.entries(groupMap).flatMap(([group, positions]) => positions.length ? positions : [group])));
    };
    const fallbackLevelSourcesForWorkline = (worklineName: string) => {
      const seen = new Set<string>();
      return Object.entries(groupMapForWorkline(worklineName)).flatMap(([groupName, positions]) => {
        const items = positions.length
          ? positions.map((positionName) => ({ name: positionName, groupName, source: "position" }))
          : [{ name: groupName, groupName, source: "job-family" }];

        return items.filter((item) => {
          if (seen.has(item.name)) return false;
          seen.add(item.name);
          return true;
        });
      });
    };
    const setLevelItemsForWorkline = (worklineName: string, nextLevels: string[]) => {
      const uniqueLevels = Array.from(new Set(nextLevels));
      applyLevelsByWorkline({
        ...levelsByWorkline,
        [worklineName]: uniqueLevels
      });
    };
    const setExpectedLevelForItem = (worklineName: string, levelName: string, expectedLevel: number | null) => {
      applyLevelExpectationsByWorkline({
        ...levelExpectationsByWorkline,
        [worklineName]: {
          ...(levelExpectationsByWorkline[worklineName] || {}),
          [levelName]: expectedLevel
        }
      });
    };
    const groupMapForWorkline = (worklineName: string): Record<string, string[]> => {
      const groups = jobFamiliesByWorkline?.[worklineName] || {};
      if (Array.isArray(groups)) {
        return groups.reduce((carry: Record<string, string[]>, groupName: string) => {
          carry[groupName] = [];
          return carry;
        }, {});
      }
      return groups;
    };
    const setGroupMapForWorkline = (worklineName: string, groups: Record<string, string[]>) => {
      applyJobFamiliesByWorkline({
        ...jobFamiliesByWorkline,
        [worklineName]: groups
      });
    };

    const addSupportWork = (dept: string) => {
      const name = (newSupportWorkNames.value[dept] || "").trim();
      if (!name) return;
      const works = supportOrg[dept] || [];
      if (works.some((item: any) => item.work === name)) return;
      if (isSavingAddItem.value) return;
      setIsSavingAddItem(true);
      postStructure("admin.structure.support-works.store", { division_name: dept, name }, () => {
        supportOrg = { ...supportOrg, [dept]: [...works, { work: name, units: [] }] };
        setSupportOrg(supportOrg);
        setNewSupportWorkNames((current) => ({ ...current, [dept]: "" }));
        setActiveInlineAdd("");
        setIsSavingAddItem(false);
      });
    };

    const addSupportUnit = (dept: string, workName: string) => {
      const workPath = [dept, workName].join(" > ");
      const name = (newSupportUnitNames.value[workPath] || "").trim();
      if (!name) return;
      const works = supportOrg[dept] || [];
      if (works.some((item: any) => item.work === workName && (item.units || []).some((unit: any) => (typeof unit === "string" ? unit : unit.name) === name))) return;
      if (isSavingAddItem.value) return;
      setIsSavingAddItem(true);
      postStructure("admin.structure.support-units.store", {
        workline_name: supportWorklineName(),
        division_name: dept,
        work_name: workName,
        name
      }, () => {
        supportOrg = {
          ...supportOrg,
          [dept]: works.map((item: any) =>
          item.work === workName ?
          { ...item, units: [...(item.units || []), { name, positions: [] }] } :
          item
          )
        };
        setSupportOrg(supportOrg);
        setNewSupportUnitNames((current) => ({ ...current, [workPath]: "" }));
        setActiveInlineAdd("");
        setIsSavingAddItem(false);
      });
    };

    const startEdit = (type: string, oldName: string, extras?: any) => {
      setEditingId({ type, oldName, ...extras });
      setNewValue(oldName);
      const rankWorklineName = extras?.worklineName || extras?.parent || (type === "support-rank" ? supportWorklineName() : "สายวิชาการ");
      const expectedLevel = type === "rank" || type === "academic-rank" || type === "support-rank"
        ? expectedLevelForItem(rankWorklineName, oldName)
        : "1";
      setEditExpectedLevel(expectedLevel || "1");
      setEditFullName(type === "comp-type" ? getCompetencyTypeFullName(extras?.item) : "");
      setEditDesc(type === "comp-type" ? getCompetencyTypeDesc(extras?.item) : "");
    };

    const saveEdit = () => {
      if (!newValue.value.trim()) return;
      const { type, oldName, parent, workName, worklineName, unitName } = editingItem.value;
      switch (type) {
        case "academic-dept":
          putStructure("admin.structure.job-families.update", { workline_name: "สายวิชาการ", old_name: oldName, name: newValue.value }, () => {
            const groups = groupMapForWorkline("สายวิชาการ");
            const nextGroups = { ...groups, [newValue.value]: groups[oldName] || [] };
            delete nextGroups[oldName];
            setGroupMapForWorkline("สายวิชาการ", nextGroups);
            setEditingId(null);
          });
          return;
        case "admin-dept":
          putStructure("admin.structure.job-families.update", { workline_name: "สายงานบริหาร", old_name: oldName, name: newValue.value }, () => {
            const groups = groupMapForWorkline("สายงานบริหาร");
            const nextGroups = { ...groups, [newValue.value]: groups[oldName] || [] };
            delete nextGroups[oldName];
            setGroupMapForWorkline("สายงานบริหาร", nextGroups);
            setEditingId(null);
          });
          return;
        case "custom-dept":
          putStructure("admin.structure.job-families.update", { workline_name: parent, old_name: oldName, name: newValue.value }, () => {
            const groups = groupMapForWorkline(parent);
            const nextGroups = { ...groups, [newValue.value]: groups[oldName] || [] };
            delete nextGroups[oldName];
            setGroupMapForWorkline(parent, nextGroups);
            setEditingId(null);
          });
          return;
        case "support-dept":{
            const nextSupportPositionGroups = { ...supportPositionGroups };
            nextSupportPositionGroups[newValue.value] = nextSupportPositionGroups[oldName] || [];
            delete nextSupportPositionGroups[oldName];
            const targetWorklineName = supportWorklineName();
            putStructure("admin.structure.support-departments.update", { old_name: oldName, name: newValue.value }, () => {
              supportOrg = { ...supportOrg, [newValue.value]: supportOrg[oldName] || [] };
              delete supportOrg[oldName];
              setSupportOrg(supportOrg);
              setEditingId(null);
            });
            return;
          }
        case "support-group-pos":
        case "custom-group-pos":
          putStructure("admin.structure.positions.update", { workline_name: workName, job_family_name: parent, old_name: oldName, name: newValue.value }, () => {
            if (type === "support-group-pos") {
              setGroupMapForWorkline(supportWorklineName(), {
                ...supportPositionGroups,
                [parent]: (supportPositionGroups[parent] || []).map((v) => v === oldName ? newValue.value : v)
              });
            }
            if (type === "custom-group-pos") {
              const groups = groupMapForWorkline(workName);
              setGroupMapForWorkline(workName, {
                ...groups,
                [parent]: (groups[parent] || []).map((v) => v === oldName ? newValue.value : v)
              });
            }
            setEditingId(null);
          });
          return;
        case "support-work":{
            const nextSupportOrg = { ...supportOrg };
            if (parent && nextSupportOrg[parent]) {
              putStructure("admin.structure.support-works.update", { division_name: parent, old_name: oldName, name: newValue.value }, () => {
                nextSupportOrg[parent] = nextSupportOrg[parent].map((w: any) => w.work === oldName ? { ...w, work: newValue.value } : w);
                setSupportOrg(nextSupportOrg);
                setEditingId(null);
              });
              return;
            }
            break;
          }
        case "support-unit-position":{
            const nextSupportOrg = { ...supportOrg };
            if (parent && workName && unitName && nextSupportOrg[parent]) {
              putStructure("admin.structure.positions.update", {
                division_name: parent,
                work_name: workName,
                unit_name: unitName,
                old_name: oldName,
                name: newValue.value
              }, () => {
                nextSupportOrg[parent] = nextSupportOrg[parent].map((work: any) => work.work !== workName ? work : {
                  ...work,
                  units: (work.units || []).map((unit: any) => {
                    const currentUnitName = typeof unit === "string" ? unit : unit.name;
                    if (currentUnitName !== unitName || typeof unit === "string") return unit;

                    return {
                      ...unit,
                      positions: (unit.positions || []).map((position: string) => position === oldName ? newValue.value : position)
                    };
                  })
                });
                setSupportOrg(nextSupportOrg);
                setEditingId(null);
              });
              return;
            }
            break;
          }
        case "support-unit":{
            const nextSupportOrg = { ...supportOrg };
            if (parent && workName && nextSupportOrg[parent]) {
              putStructure("admin.structure.support-units.update", {
                workline_name: supportWorklineName(),
                division_name: parent,
                work_name: workName,
                old_name: oldName,
                name: newValue.value
              }, () => {
                nextSupportOrg[parent] = nextSupportOrg[parent].map((w: any) => w.work === workName ? { ...w, units: w.units.map((u: any) => (typeof u === "string" ? u : u.name) === oldName ? (typeof u === "string" ? newValue.value : { ...u, name: newValue.value }) : u) } : w);
                setSupportOrg(nextSupportOrg);
                setEditingId(null);
              });
              return;
            }
            break;
          }
        case "academic-pos":
          putStructure("admin.structure.job-families.update", { workline_name: "สายวิชาการ", old_name: oldName, name: newValue.value }, () => {
            setAcademicPos(academicPos.map((v) => v === oldName ? newValue.value : v));
            setEditingId(null);
          });
          return;
        case "support-pos":setSupportPos(supportPos.map((v) => v === oldName ? newValue.value : v));break;
        case "admin-pos":
          putStructure("admin.structure.job-families.update", { workline_name: "สายงานบริหาร", old_name: oldName, name: newValue.value }, () => {
            setAdminPos(adminPos.map((v) => v === oldName ? newValue.value : v));
            setEditingId(null);
          });
          return;
        case "rank":
        case "academic-rank":
        case "support-rank":{
          const targetWorklineName = worklineName || parent || (type === "support-rank" ? supportWorklineName() : "สายวิชาการ");
          const expectedLevel = Number(editExpectedLevel.value || 1);
          putStructure("admin.structure.levels.update", { workline_name: targetWorklineName, old_name: oldName, name: newValue.value, expected_level: expectedLevel }, () => {
            setLevelItemsForWorkline(targetWorklineName, levelItemsForWorkline(targetWorklineName).map((v) => v === oldName ? newValue.value : v));
            if (oldName !== newValue.value) {
              const currentExpectations = levelExpectationsByWorkline[targetWorklineName] || {};
              const nextExpectations = { ...currentExpectations, [newValue.value]: expectedLevel };
              delete nextExpectations[oldName];
              applyLevelExpectationsByWorkline({
                ...levelExpectationsByWorkline,
                [targetWorklineName]: nextExpectations
              });
            } else {
              setExpectedLevelForItem(targetWorklineName, newValue.value, expectedLevel);
            }
            setEditingId(null);
          });
          return;
        }
        case "workline":
          putStructure("admin.structure.worklines.update", { old_name: oldName, name: newValue.value }, () => {
            applyWorklines(worklines.map((v) => v === oldName ? newValue.value : v));
            const nextGroups = { ...jobFamiliesByWorkline, [newValue.value]: jobFamiliesByWorkline[oldName] || {} };
            delete nextGroups[oldName];
            applyJobFamiliesByWorkline(nextGroups);
            const nextLevels = { ...levelsByWorkline, [newValue.value]: levelsByWorkline[oldName] || [] };
            delete nextLevels[oldName];
            applyLevelsByWorkline(nextLevels);
            const nextExpectations = { ...levelExpectationsByWorkline, [newValue.value]: levelExpectationsByWorkline[oldName] || {} };
            delete nextExpectations[oldName];
            applyLevelExpectationsByWorkline(nextExpectations);
            setEditingId(null);
          });
          return;
        case "comp-type":
          if (!editFullName.value.trim() || !editDesc.value.trim()) return;
          {
            const payload = {
              code: newValue.value.trim(),
              full_name: editFullName.value.trim(),
              description: editDesc.value.trim()
            };
            const id = getCompetencyTypeId(editingItem.value.item);
            if (id) {
              router.put(route("admin.competency-types.update", id), payload, {
                ...persistOptions,
                onSuccess: (responsePage: any) => {
                  syncCompetencyTypesFromPage(responsePage);
                  setEditingId(null);
                }
              });
            } else {
              router.post(route("admin.competency-types.store"), payload, {
                ...persistOptions,
                onSuccess: (responsePage: any) => {
                  syncCompetencyTypesFromPage(responsePage);
                  setEditingId(null);
                }
              });
            }
            return;
          }
      }
      setEditingId(null);
    };

    const deleteItem = (confirmed = false) => {
      const { type, oldName, parent, workName, worklineName, unitName } = editingItem.value;
      if (!confirmed && activeTab.value === "workline") {
        const count = type === "custom-dept" ? (groupMapForWorkline(parent)[oldName] || []).length : null;
        if (!window.confirm(`ยืนยันลบ “${oldName}”?${count !== null ? `\nมีตำแหน่งภายใต้รายการนี้ ${count} ตำแหน่ง` : ""}\nระบบจะตรวจสอบข้อมูลอ้างอิงก่อนลบ และไม่สามารถย้อนกลับได้`)) return;
      }

      switch (type) {
        case "academic-dept":
          deleteStructure("admin.structure.job-families.destroy", { workline_name: "สายวิชาการ", name: oldName }, () => {
            const nextGroups = { ...groupMapForWorkline("สายวิชาการ") };
            delete nextGroups[oldName];
            setGroupMapForWorkline("สายวิชาการ", nextGroups);
            setEditingId(null);
          });
          return;
        case "admin-dept":
          deleteStructure("admin.structure.job-families.destroy", { workline_name: "สายงานบริหาร", name: oldName }, () => {
            const nextGroups = { ...groupMapForWorkline("สายงานบริหาร") };
            delete nextGroups[oldName];
            setGroupMapForWorkline("สายงานบริหาร", nextGroups);
            setEditingId(null);
          });
          return;
        case "custom-dept":
          deleteStructure("admin.structure.job-families.destroy", { workline_name: parent, name: oldName }, () => {
            const nextGroups = { ...groupMapForWorkline(parent) };
            delete nextGroups[oldName];
            setGroupMapForWorkline(parent, nextGroups);
            setEditingId(null);
          });
          return;
        case "support-dept":{
            const nextSupportPositionGroups = { ...supportPositionGroups };
            delete nextSupportPositionGroups[oldName];
            deleteStructure("admin.structure.support-departments.destroy", { name: oldName }, () => {
              supportOrg = { ...supportOrg };
              delete supportOrg[oldName];
              setSupportOrg(supportOrg);
              setEditingId(null);
            });
            return;
          }
        case "support-group-pos":
        case "custom-group-pos":
          deleteStructure("admin.structure.positions.destroy", { workline_name: workName, job_family_name: parent, name: oldName }, () => {
            if (type === "support-group-pos") {
              setGroupMapForWorkline(supportWorklineName(), {
                ...supportPositionGroups,
                [parent]: (supportPositionGroups[parent] || []).filter((v) => v !== oldName)
              });
            }
            if (type === "custom-group-pos") {
              const groups = groupMapForWorkline(workName);
              setGroupMapForWorkline(workName, {
                ...groups,
                [parent]: (groups[parent] || []).filter((v) => v !== oldName)
              });
            }
            setEditingId(null);
          });
          return;
        case "support-work":{
            const nextSupportOrg = { ...supportOrg };
            if (parent && nextSupportOrg[parent]) {
              deleteStructure("admin.structure.support-works.destroy", { division_name: parent, name: oldName }, () => {
                nextSupportOrg[parent] = nextSupportOrg[parent].filter((w: any) => w.work !== oldName);
                setSupportOrg(nextSupportOrg);
                setEditingId(null);
              });
              return;
            }
            break;
          }
        case "support-unit-position":{
            if (parent && workName && unitName) {
              deleteSupportUnitPosition(parent, workName, unitName, oldName);
              setEditingId(null);
              return;
            }
            break;
          }
        case "support-unit":{
            const nextSupportOrg = { ...supportOrg };
            if (parent && workName && nextSupportOrg[parent]) {
              deleteStructure("admin.structure.support-units.destroy", {
                workline_name: supportWorklineName(),
                division_name: parent,
                work_name: workName,
                name: oldName
              }, () => {
                nextSupportOrg[parent] = nextSupportOrg[parent].map((w: any) => w.work === workName ? { ...w, units: w.units.filter((u: any) => (typeof u === "string" ? u : u.name) !== oldName) } : w);
                setSupportOrg(nextSupportOrg);
                setEditingId(null);
              });
              return;
            }
            break;
          }
        case "academic-pos":
          deleteStructure("admin.structure.job-families.destroy", { workline_name: "สายวิชาการ", name: oldName }, () => {
            setAcademicPos(academicPos.filter((v) => v !== oldName));
            setEditingId(null);
          });
          return;
        case "support-pos":setSupportPos(supportPos.filter((v) => v !== oldName));break;
        case "admin-pos":
          deleteStructure("admin.structure.job-families.destroy", { workline_name: "สายงานบริหาร", name: oldName }, () => {
            setAdminPos(adminPos.filter((v) => v !== oldName));
            setEditingId(null);
          });
          return;
        case "rank":
        case "academic-rank":
        case "support-rank":{
          const targetWorklineName = worklineName || parent || (type === "support-rank" ? supportWorklineName() : "สายวิชาการ");
          deleteStructure("admin.structure.levels.destroy", { workline_name: targetWorklineName, name: oldName }, () => {
            setLevelItemsForWorkline(targetWorklineName, levelItemsForWorkline(targetWorklineName).filter((v) => v !== oldName));
            const nextExpectations = { ...(levelExpectationsByWorkline[targetWorklineName] || {}) };
            delete nextExpectations[oldName];
            applyLevelExpectationsByWorkline({
              ...levelExpectationsByWorkline,
              [targetWorklineName]: nextExpectations
            });
            setEditingId(null);
          });
          return;
        }
        case "workline":
          deleteStructure("admin.structure.worklines.destroy", { name: oldName }, () => {
            applyWorklines(worklines.filter((v) => v !== oldName));
            const nextGroups = { ...jobFamiliesByWorkline };
            delete nextGroups[oldName];
            applyJobFamiliesByWorkline(nextGroups);
            const nextLevels = { ...levelsByWorkline };
            delete nextLevels[oldName];
            applyLevelsByWorkline(nextLevels);
            setEditingId(null);
          });
          return;
        case "comp-type":{
            const id = getCompetencyTypeId(editingItem.value.item);
            if (id) {
              router.delete(route("admin.competency-types.destroy", id), {
                ...persistOptions,
                onSuccess: (responsePage: any) => {
                  syncCompetencyTypesFromPage(responsePage);
                  setEditingId(null);
                }
              });
            } else {
              applyCompetencyTypes(competencyTypeList.value.filter((v) => getCompetencyTypeCode(v) !== oldName));
              setEditingId(null);
            }
            return;
          }
      }
      setEditingId(null);
    };

    const deleteSupportUnitPosition = (divisionName: string, workName: string, unitName: string, positionName: string) => {
      deleteStructure("admin.structure.positions.destroy", {
        division_name: divisionName,
        work_name: workName,
        unit_name: unitName,
        name: positionName
      }, () => {
        supportOrg = {
          ...supportOrg,
          [divisionName]: (supportOrg[divisionName] || []).map((work: any) => work.work !== workName ? work : {
            ...work,
            units: (work.units || []).map((unit: any) => {
              const currentUnitName = typeof unit === "string" ? unit : unit.name;
              if (currentUnitName !== unitName || typeof unit === "string") return unit;

              return {
                ...unit,
                positions: (unit.positions || []).filter((position: string) => position !== positionName)
              };
            })
          })
        };
        setSupportOrg(supportOrg);
      });
    };

    const openAddItem = () => {
      const nextItem = activeTab.value === "comp" ?
      { category: "comp", type: "1", name: "", fullName: "", desc: "", parent: "", grandparent: "" } :
      { category: "workline", type: "1", name: "", fullName: "", desc: "", parent: "", grandparent: "" };
      setShowAddModal(true);
      setAddItemData(nextItem);
    };

    const isOrganizationPositionModal = () => ["pos", "support-unit-position"].includes(addItemData.value.category);
    const isFamilyPositionModal = () => addItemData.value.category === "pos";

    const getAddModalCopy = () => {
      if (addItemData.value.category === "workline-position") return { title: `เพิ่มตำแหน่งระดับสายงาน ${addItemData.value.worklineName}`, label: "ชื่อตำแหน่ง" };
      if (addItemData.value.category === "position-title-edit") return { title: "แก้ไขตำแหน่ง", label: "ชื่อตำแหน่ง" };
      if (addItemData.value.category === "position-title-workline") return { title: "กำหนดสายงานของตำแหน่ง", label: "ตำแหน่ง" };
      const typeLabel = addItemData.value.worklineName ||
      (addItemData.value.type === "1" ?
      "สายวิชาการ" :
      addItemData.value.type === "2" ?
      "สายสนับสนุน" :
      "สายงานบริหาร");

      if (addItemData.value.category === "workline") return { title: "เพิ่มสายงาน", label: "ชื่อสายงาน" };
      if (addItemData.value.category === "position-title") return { title: "เพิ่มตำแหน่งทั้งหมด", label: "ชื่อตำแหน่ง" };
      if (addItemData.value.category === "support-dept") return { title: "เพิ่มฝ่าย", label: "ชื่อฝ่าย" };
      if (addItemData.value.category === "support-unit-position") return { title: `เพิ่มตำแหน่งในหน่วย ${addItemData.value.unitName || ""}`, label: "ตำแหน่งที่ต้องการเพิ่ม" };
      if (addItemData.value.category === "comp") return { title: "เพิ่มประเภทสมรรถนะ", label: "รหัสประเภทสมรรถนะ" };
      if (addItemData.value.category === "dept") {
        return normalizeWorklineName(addItemData.value.worklineName || typeLabel) === "วิชาการ" ?
          { title: "เพิ่มภาควิชา/หน่วยงาน", label: "ชื่อภาควิชา/หน่วยงาน" } :
          { title: `เพิ่มกลุ่มงาน${typeLabel}`, label: "ชื่อกลุ่มงาน" };
      }
      if (addItemData.value.category === "pos") {
        return {
          title: addItemData.value.parent ? `เพิ่มตำแหน่งในภาควิชา/หน่วยงาน ${addItemData.value.parent}` : `เพิ่มตำแหน่ง${typeLabel}`,
          label: "ตำแหน่งที่ต้องการเพิ่ม"
        };
      }
      if (addItemData.value.category === "rank") return { title: `เพิ่มระดับตำแหน่ง${typeLabel}`, label: "ชื่อระดับตำแหน่ง" };
      if (addItemData.value.category === "work") return { title: `เพิ่มงาน ${addItemData.value.parent}`, label: "ชื่องาน" };
      if (addItemData.value.category === "unit") return { title: `เพิ่มหน่วย ${addItemData.value.parent}`, label: "ชื่อหน่วย" };
      return { title: "เพิ่มรายการ", label: "ชื่อรายการ" };
    };

    const clearAddNameAndFocus = () => {
      setAddItemData({ ...addItemData.value, name: "" });
      requestAnimationFrame(() => addNameInput.value?.focus());
    };

    const saveAddItem = () => {
      if (isSavingAddItem.value) return;

      const { category, type, name, fullName, desc, worklineName, parent, grandparent } = addItemData.value;
      const trimmedName = name.trim();
      if (trimmedName) {
        if (category === "position-title-edit") {
          setIsSavingAddItem(true);
          putStructure("admin.structure.position-titles.update", {
            position_title_id: addItemData.value.positionTitleId, name: trimmedName
          }, () => {setIsSavingAddItem(false); setShowAddModal(false);});
          return;
        }
        if (category === "position-title-workline") {
          setIsSavingAddItem(true);
          putStructure("admin.structure.position-titles.workline", {
            position_title_id: addItemData.value.positionTitleIdForWorkline,
            workline_id: addItemData.value.worklineId
          }, () => {setIsSavingAddItem(false); setShowAddModal(false);});
          return;
        }
        if (category === "workline-position") {
          if (!addItemData.value.positionTitleId) return;
          setIsSavingAddItem(true);
          postStructure("admin.structure.workline-positions.store", {
            workline_id: addItemData.value.worklineId, position_title_id: addItemData.value.positionTitleId
          }, () => {setIsSavingAddItem(false); setShowAddModal(false);});
          return;
        }
        if (category === "position-title") {
          setIsSavingAddItem(true);
          postStructure("admin.structure.position-titles.store", {
            workline_id: addItemData.value.worklineId,
            name: trimmedName,
            position_type_name: addItemData.value.positionTypeName || null,
          }, () => {
            setIsSavingAddItem(false);
            setShowAddModal(false);
          });
          return;
        }
        if (category === "pos" && type === "2" && !parent) return;
        if (category === "support-unit-position") {
          const divisionName = addItemData.value.grandparent;
          const workName = addItemData.value.workName;
          const unitName = addItemData.value.unitName;
          setIsSavingAddItem(true);
          postStructure("admin.structure.positions.store", {
            division_name: divisionName,
            work_name: workName,
            unit_name: unitName,
            name: trimmedName,
            position_title_id: addItemData.value.positionTitleId || null
          }, () => {
            supportOrg = {
              ...supportOrg,
              [divisionName]: (supportOrg[divisionName] || []).map((work: any) => work.work !== workName ? work : {
                ...work,
                units: (work.units || []).map((unit: any) => (typeof unit === "string" ? unit : unit.name) !== unitName ? unit : {
                  ...unit,
                  positions: [...(unit.positions || []), trimmedName]
                })
              })
            };
            setSupportOrg(supportOrg);
            setIsSavingAddItem(false);
            setShowAddModal(false);
          });
          return;
        }
        if (category === "support-dept") {
          if (supportOrg[trimmedName]) {
            alert(`มีฝ่าย "${trimmedName}" แล้ว`);
            return;
          }
          setIsSavingAddItem(true);
          postStructure("admin.structure.support-departments.store", { name: trimmedName }, () => {
            supportOrg = { ...supportOrg, [trimmedName]: [] };
            setSupportOrg(supportOrg);
            setIsSavingAddItem(false);
            setShowAddModal(false);
            setAddItemData({ ...addItemData.value, name: "" });
          });
          return;
        } else if (category === "dept") {
          const targetWorklineName = worklineName || worklineNameFromType(type);
          if (Object.keys(groupMapForWorkline(targetWorklineName)).includes(trimmedName)) {
            alert(`มีภาควิชา/หน่วยงาน "${trimmedName}" ใน${targetWorklineName}แล้ว`);
            return;
          }
          setIsSavingAddItem(true);
          postStructure("admin.structure.job-families.store", { workline_name: targetWorklineName, name: trimmedName }, () => {
            setGroupMapForWorkline(targetWorklineName, {
              ...groupMapForWorkline(targetWorklineName),
              [trimmedName]: []
            });
            setIsSavingAddItem(false);
            clearAddNameAndFocus();
          });
          return;
        } else if (category === "work") {
          const nextSupportOrg = { ...supportOrg };
          if (parent && nextSupportOrg[parent]) {
            nextSupportOrg[parent] = [...nextSupportOrg[parent], { work: trimmedName, units: [] }];
            setSupportOrg(nextSupportOrg);
          }
        } else if (category === "unit") {
          const nextSupportOrg = { ...supportOrg };
          if (grandparent && parent && nextSupportOrg[grandparent]) {
            nextSupportOrg[grandparent] = nextSupportOrg[grandparent].map((w: any) => w.work === parent ? { ...w, units: [...w.units, { name: trimmedName, positions: [] }] } : w);
            setSupportOrg(nextSupportOrg);
          }
        } else if (category === "pos") {
          if (parent) {
            const targetWorklineName = worklineName || worklineNameFromType(type);
            if ((groupMapForWorkline(targetWorklineName)[parent] || []).includes(trimmedName)) {
              alert(`มีตำแหน่ง "${trimmedName}" ในกลุ่มงาน ${parent} แล้ว`);
              return;
            }
            setIsSavingAddItem(true);
            postStructure("admin.structure.positions.store", { workline_name: targetWorklineName, job_family_name: parent, name: trimmedName, position_title_id: addItemData.value.positionTitleId || null }, () => {
              const groups = groupMapForWorkline(targetWorklineName);
              setGroupMapForWorkline(targetWorklineName, {
                ...groups,
                [parent]: [...(groups[parent] || []), trimmedName]
              });
              setAddItemData({
                ...addItemData.value,
                existingPositions: [...(addItemData.value.existingPositions || []), trimmedName],
                positionTitleId: ""
              });
              setIsSavingAddItem(false);
              clearAddNameAndFocus();
            });
            return;
          }
        } else if (category === "rank") {
          const targetWorklineName = worklineName || worklineNameFromType(type);
          if (levelItemsForWorkline(targetWorklineName).includes(trimmedName)) {
            alert(`มีระดับตำแหน่ง "${trimmedName}" ใน${targetWorklineName}แล้ว`);
            return;
          }
          const expectedLevel = Number(addItemData.value.expectedLevel || 1);
          setIsSavingAddItem(true);
          postStructure("admin.structure.levels.store", { workline_name: targetWorklineName, name: trimmedName, expected_level: expectedLevel }, () => {
            setLevelItemsForWorkline(targetWorklineName, [...levelItemsForWorkline(targetWorklineName), trimmedName]);
            setExpectedLevelForItem(targetWorklineName, trimmedName, expectedLevel);
            setIsSavingAddItem(false);
            clearAddNameAndFocus();
          });
          return;
        } else if (category === "workline") {
          if (worklines.includes(trimmedName)) {
            alert(`มีสายงาน "${trimmedName}" แล้ว`);
            return;
          }
          setIsSavingAddItem(true);
          postStructure("admin.structure.worklines.store", { name: trimmedName }, () => {
            applyWorklines([trimmedName, ...worklines]);
            applyJobFamiliesByWorkline({
              [trimmedName]: {},
              ...jobFamiliesByWorkline
            });
            applyLevelsByWorkline({
              [trimmedName]: [],
              ...levelsByWorkline
            });
            setIsSavingAddItem(false);
            clearAddNameAndFocus();
          });
          return;
        } else if (category === "comp") {
          if (!fullName.trim() || !desc.trim()) return;
          router.post(route("admin.competency-types.store"), {
            code: trimmedName,
            full_name: fullName.trim(),
            description: desc.trim()
          }, {
            ...persistOptions,
            onSuccess: (responsePage: any) => {
              syncCompetencyTypesFromPage(responsePage);
              setShowAddModal(false);
            }
          });
          return;
        }
        clearAddNameAndFocus();
      }
    };
    const editIcon = () => <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m15 5 4 4M4 20l4-1L20 7a2.8 2.8 0 0 0-4-4L4 15z"/></svg>;
    const collapsedOrgCards = ref<Record<string, boolean>>({});
    const orgCardKey = (workline: string, name: string) => JSON.stringify([workline, name]);
    const collapseArrow = (workline: string, name: string) => <button class="org-collapse-toggle" type="button" aria-label={`${collapsedOrgCards.value[orgCardKey(workline, name)] ? 'ขยาย' : 'พับ'} ${name}`} aria-expanded={!collapsedOrgCards.value[orgCardKey(workline, name)]} onClick={() => {
      const key = orgCardKey(workline, name);
      collapsedOrgCards.value = { ...collapsedOrgCards.value, [key]: !collapsedOrgCards.value[key] };
    }}><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m7 10 5 5 5-5" /></svg></button>;
    const openDepartmentAdd = (workline: string) => {
      setAddItemData({ category: "dept", type: "", name: "", worklineName: workline, parent: "", grandparent: "" });
      setShowAddModal(true);
    };
    const openPositionAdd = (workline: string, department: string, positions: string[]) => {
      setAddItemData({ category: "pos", type: "", name: "", worklineName: workline, parent: department, grandparent: "", existingPositions: [...positions], positionTitleId: "" });
      setShowAddModal(true);
    };
    const deleteMenu = (name: string, count: number, type: string, extras?: any) => <details class="org-action-menu" onKeydown={(event: KeyboardEvent) => {
      if (event.key === "Escape") { const menu = event.currentTarget as HTMLDetailsElement; menu.open = false; menu.querySelector("summary")?.focus(); }
    }}>
      <summary aria-label={`เมนูเพิ่มเติม ${name}`} title="เมนูเพิ่มเติม">⋯</summary>
      <div class="org-action-popover"><button class="org-menu-edit" type="button" onClick={(event: MouseEvent) => {
        const menu = (event.currentTarget as HTMLElement).closest('details');
        if (menu) menu.open = false;
        startEdit(type, name, extras);
      }}>{editIcon()} แก้ไข</button><button type="button" onClick={(event: MouseEvent) => {
        const menu = (event.currentTarget as HTMLElement).closest("details");
        if (menu) menu.open = false;
        if (!window.confirm(`ยืนยันลบ “${name}”?\nมีตำแหน่งภายใต้รายการนี้ ${count} ตำแหน่ง\nระบบเดิมจะไม่อนุญาตให้ลบหากยังมีตำแหน่งหรือข้อมูลอ้างอิง กรุณานำข้อมูลเหล่านั้นออกก่อน\nเมื่อลบสำเร็จจะไม่สามารถย้อนกลับได้`)) return;
        startEdit(type, name, extras);
        deleteItem(true);
        setEditingId(null);
      }}>{trashIcon()} ลบ</button></div>
    </details>;
    return () =>


    <>
      <div class="flex ic jb mb20">
        <div>
          <div class="sec-t">จัดการโครงสร้างองค์กรและสมรรถนะ</div>
          <div class="sec-s">ภาควิชา/หน่วยงาน โครงสร้างสายสนับสนุน ระดับตำแหน่ง และประเภทสมรรถนะ</div>
        </div>
      </div>
      <div class="structure-tabs mb20">
        <button class={`structure-tab ${activeTab.value === "chart" ? "active" : ""}`} onClick={() => setActiveTab("chart")}>แผนผังองค์กร</button>
	        <button class={`structure-tab ${activeTab.value === "workline" ? "active" : ""}`} onClick={() => setActiveTab("workline")}>จัดการรายการองค์กร</button>
        <button class={`structure-tab ${activeTab.value === "catalog" ? "active" : ""}`} onClick={() => setActiveTab("catalog")}>ตำแหน่งทั้งหมด</button>
        <button class={`structure-tab ${activeTab.value === "pos" ? "active" : ""}`} onClick={() => setActiveTab("pos")}>ระดับตำแหน่ง</button>
        <button class={`structure-tab ${activeTab.value === "comp" ? "active" : ""}`} onClick={() => setActiveTab("comp")}>ประเภทสมรรถนะ</button>
      </div>

      <div class="anim-fade-in" data-structure-version={structureVersion.value}>
        <div class={`structure-shell ${activeTab.value === "workline" ? "workline-shell" : ""} ${activeTab.value === "catalog" ? "catalog-shell" : ""} ${activeTab.value === "pos" ? "level-shell" : ""} ${activeTab.value === "comp" ? "comp-shell" : ""}`}>
          {activeTab.value === "chart" ? <OrganizationChart data={(__props as any).organizationChart} /> : activeTab.value === "workline" ?
          <div class="structure-pane">
              <div class="workline-page-head">
                <div>
                  <div class="structure-heading">โครงสร้างองค์กร</div>
                  <p>จัดลำดับสังกัดและตำแหน่งที่ใช้กับบุคลากรในระบบ</p>
                </div>
              </div>
              <div class="structure-stack workline-stack">
                {worklines.map((wl) => {
	                const groupMap = groupMapForWorkline(wl);
	                const groupNames = Object.keys(groupMap);
                  const isSupport = normalizeWorklineName(wl) === "สนับสนุน";
                  const foldNames = isSupport ? Object.keys(supportOrg) : groupNames;
                  const allCollapsed = foldNames.length > 0 && foldNames.every(name => collapsedOrgCards.value[orgCardKey(wl, name)]);
	                return (
                  <section key={wl} class="structure-section workline-section">
                      <div class="structure-section-head">
                        <div class="structure-section-title"><span class={`workline-mark ${isSupport ? "support" : "academic"}`}></span><div><strong>{wl}</strong><small>{isSupport ? `${Object.keys(supportOrg).length} ฝ่าย` : `${groupNames.length} ภาควิชา/หน่วยงาน`}</small></div></div>
                        <div class="flex g8">
                          <button class="btn btn-s btn-sm" type="button" disabled={!foldNames.length} onClick={() => {
                            const next = { ...collapsedOrgCards.value };
                            foldNames.forEach(name => { next[orgCardKey(wl, name)] = !allCollapsed; });
                            collapsedOrgCards.value = next;
                          }}>{allCollapsed ? 'ขยายทั้งหมด' : 'พับทั้งหมด'}</button>
	                          {!isSupport && <button
                          class="btn btn-s btn-sm"
                          onClick={() => {
                            setAddItemData({
                              category: "dept",
                              type: "",
                              name: "",
                              worklineName: wl,
                              parent: "",
                              grandparent: ""
                            });
                            setShowAddModal(true);
                          }}>
                          
	                            + เพิ่มภาควิชา/หน่วยงาน
	                          </button>}
                            {isSupport && <button class="btn btn-s btn-sm" onClick={() => {setAddItemData({ category: "support-dept", type: "2", name: "", worklineName: wl, parent: "", grandparent: "" });setShowAddModal(true);}}>+ เพิ่มฝ่าย</button>}
                        </div>
                      </div>

                      {normalizeWorklineName(wl) === "บริหาร" && <section class="management-workline-positions">
                        <div class="flex justify-between items-center g8">
                          <div><strong>ตำแหน่งระดับสายงาน</strong><p class="muted fs12">ตำแหน่งที่ไม่สังกัดภาควิชา/หน่วยงาน สามารถแก้ไขชื่อให้เหมาะกับองค์กรได้</p></div>
                          <button class="compact-add" type="button" onClick={() => {
                            const workline = catalogWorklines().find((item: any) => item.name === wl);
                            setAddItemData({ category: "workline-position", name: "", worklineName: wl, worklineId: String(workline?.id || ""), positionTypeName: "" });
                            setShowAddModal(true);
                          }}>+ เพิ่มตำแหน่งระดับสายงาน</button>
                        </div>
                        <div class="flex g8 flex-wrap">{worklinePositions(wl).map((item: any) => <span key={item.id} class="support-position-chip organization-position pos-chip" tabIndex={0}><span>{item.name}</span><span class="chip-actions"><button type="button" onClick={() => editCatalogPosition(item)} aria-label={`แก้ไขตำแหน่ง ${item.name}`} title="แก้ไขตำแหน่ง">{editIcon()}</button><button type="button" onClick={() => removeWorklinePosition(item)} aria-label={`นำตำแหน่ง ${item.name} ออก`} title="นำตำแหน่งออกจากระดับสายงาน">{trashIcon()}</button></span></span>)}</div>
                        {!worklinePositions(wl).length && <p class="muted fs12">ยังไม่มีตำแหน่งระดับสายงาน</p>}
                      </section>}
	                      {isSupport ? <>
                        <div class="support-columns">
	                          {Object.entries(supportOrg).map(([division, works]: any) => <div key={division} class="support-column">
	                            <div class="support-column-head">{collapseArrow(wl, division)}<div class="structure-name"><span class="structure-type-tag">ฝ่าย</span><div class="structure-label"><strong>{division}</strong><small>{(works || []).length} งาน</small></div></div><div class="structure-row-actions"><button class="compact-add" onClick={() => setActiveInlineAdd(`work:${division}`)}>+ เพิ่มงาน</button>{deleteMenu(division, (works || []).reduce((sum: number, work: any) => sum + (work.units || []).reduce((n: number, unit: any) => n + (unit.positions || []).length, 0), 0), "support-dept")}</div></div>
	                            <div class={`org-collapse ${collapsedOrgCards.value[orgCardKey(wl, division)] ? "is-closed" : ""}`} inert={collapsedOrgCards.value[orgCardKey(wl, division)] || undefined}><div class="org-collapse-inner">{activeInlineAdd.value === `work:${division}` && <div class="inline-add-composer"><input class="inp" value={newSupportWorkNames.value[division] || ""} onInput={(event: any) => setNewSupportWorkNames((current) => ({ ...current, [division]: event.target.value }))} placeholder="ชื่องาน" autofocus/><button class="btn btn-p btn-sm" onClick={() => addSupportWork(division)}>เพิ่ม</button><button class="btn btn-s btn-sm" onClick={() => setActiveInlineAdd("")}>ยกเลิก</button></div>}
	                            {(works || []).map((work: any) => <div key={work.work} class="support-work-card">
	                              <div class="support-work-head"><div class="structure-name"><span class="structure-type-tag muted">งาน</span><div class="structure-label"><strong>{work.work}</strong><small>{(work.units || []).length} หน่วย</small></div></div><div class="structure-row-actions"><button class="compact-add" onClick={() => setActiveInlineAdd(`unit:${division}:${work.work}`)}>+ เพิ่มหน่วย</button>{deleteMenu(work.work, (work.units || []).reduce((sum: number, unit: any) => sum + (unit.positions || []).length, 0), "support-work", { parent: division })}</div></div>
	                              <div class="support-unit-list">
                                {(work.units || []).map((rawUnit: any) => {
                                  const unit = typeof rawUnit === "string" ? { name: rawUnit, positions: [] } : rawUnit;
                                  return <div key={unit.name} class="support-unit-block">
	                                    <div class="support-unit-row"><div class="structure-name"><span class="structure-type-tag quiet">หน่วย</span><div class="structure-label"><strong>{unit.name}</strong><small>{(unit.positions || []).length} ตำแหน่ง</small></div></div><div class="structure-row-actions"><button class="compact-add subtle" onClick={() => {setAddItemData({ category: "support-unit-position", type: "2", name: "", worklineName: wl, parent: "", grandparent: division, workName: work.work, unitName: unit.name, existingPositions: [...(unit.positions || [])], positionTitleId: "" });setShowAddModal(true);}}>+ เพิ่มตำแหน่ง</button>{deleteMenu(unit.name, (unit.positions || []).length, "support-unit", { parent: division, workName: work.work })}</div></div>
	                                    {(unit.positions || []).length > 0 && <div class="support-position-inline" role="list">{(unit.positions || []).map((position: string) => <span key={position} class="support-position-chip organization-position pos-chip" tabIndex={0}><span>{position}</span><span class="chip-actions"><button type="button" onClick={() => startEdit("support-unit-position", position, { parent: division, workName: work.work, unitName: unit.name })} aria-label={`แก้ไขตำแหน่ง ${position}`} title="แก้ไขตำแหน่ง">{editIcon()}</button><button type="button" onClick={() => deleteSupportUnitPosition(division, work.work, unit.name, position)} title="นำตำแหน่งออกจากหน่วย" aria-label={`นำตำแหน่ง ${position} ออก`}>{trashIcon()}</button></span></span>)}</div>}
	                                  </div>;
                                })}
	                              </div>
	                              {activeInlineAdd.value === `unit:${division}:${work.work}` && <div class="inline-add-composer"><input class="inp" value={newSupportUnitNames.value[[division, work.work].join(" > ")] || ""} onInput={(event: any) => setNewSupportUnitNames((current) => ({ ...current, [[division, work.work].join(" > ")]: event.target.value }))} placeholder="ชื่อหน่วย" autofocus/><button class="btn btn-p btn-sm" onClick={() => addSupportUnit(division, work.work)}>เพิ่ม</button><button class="btn btn-s btn-sm" onClick={() => setActiveInlineAdd("")}>ยกเลิก</button></div>}
	                            </div>)}
	                          </div></div></div>)}
                          {!Object.keys(supportOrg).length && <div class="structure-empty">ยังไม่มีฝ่ายในสายสนับสนุน</div>}
                        </div></> : <div class="academic-department-list">
                        {groupNames.map((department) => {
                          const positions = groupMap[department] || [];
                          return <div key={department} class="academic-department-card">
                            <div class="academic-department-row">
                              {collapseArrow(wl, department)}
                              <div class="structure-name"><div class="structure-label"><strong>{department}</strong><small>{positions.length} ตำแหน่ง</small></div></div>
                              <div class="structure-row-actions">
                                <button class="compact-add" onClick={() => openPositionAdd(wl, department, positions)}>+ ตำแหน่ง</button>
                                {deleteMenu(department, positions.length, "custom-dept", { parent: wl })}
                              </div>
                            </div>
                            <div class={`org-collapse ${collapsedOrgCards.value[orgCardKey(wl, department)] ? 'is-closed' : ''}`} inert={collapsedOrgCards.value[orgCardKey(wl, department)] || undefined}>
                            <div class="org-collapse-inner"><div class="academic-position-list" role="list">
                              {positions.map((position) =>
                                <div key={position} class="academic-position-row organization-position pos-chip" role="listitem" tabIndex={0}>
                                  <span>{position}</span>
                                  <span class="chip-actions"><button type="button" onClick={() => startEdit("custom-group-pos", position, { parent: department, workName: wl })} aria-label={`แก้ไขตำแหน่ง ${position}`} title="แก้ไขตำแหน่ง">{editIcon()}</button><button type="button" onClick={() => removeFamilyPosition(wl, department, position)} aria-label={`นำตำแหน่ง ${position} ออก`} title="นำตำแหน่งออกจากภาควิชา/หน่วยงาน">{trashIcon()}</button></span>
                                </div>
                              )}
                              {positions.length === 0 && <div class="academic-position-empty"><span>ยังไม่มีตำแหน่ง</span><button class="compact-add" onClick={() => openPositionAdd(wl, department, positions)}>+ เพิ่มตำแหน่ง</button></div>}
                            </div></div></div>
                          </div>;
                        })}
                        {groupNames.length === 0 && <div class="structure-empty">ยังไม่มีภาควิชา/หน่วยงานในสายงานนี้</div>}
                        <button class="btn-add-dept" type="button" onClick={() => openDepartmentAdd(wl)}>+ เพิ่มภาควิชา/หน่วยงาน</button>
                      </div>}
                    </section>);

              })}
                {worklines.length === 0 &&
                  <div class="structure-empty">ยังไม่มีข้อมูลสายงาน</div>
                }
              </div>
            </div> :
          activeTab.value === "catalog" ?
            <div class="structure-pane">
              <div class="level-page-head">
                <div>
                  <div class="structure-heading">ตำแหน่งทั้งหมด</div>
                </div>
                <button class="btn btn-p btn-sm" onClick={() => {
                  setAddItemData({ category: "position-title", type: "", name: "", worklineId: "", positionTypeName: "", worklineName: "", parent: "", grandparent: "" });
                  setShowAddModal(true);
                }}>+ เพิ่มตำแหน่ง</button>
              </div>
              <div class="position-catalog-overview">
                <div><span>ทั้งหมด</span><strong>{positionTitles.value.length}</strong></div>
                <div><span>จาก SSO</span><strong>{positionTitles.value.filter((item: any) => item.source === "sso").length}</strong></div>
                <div><span>กรอกเอง</span><strong>{positionTitles.value.filter((item: any) => item.source !== "sso").length}</strong></div>
                <div class="attention"><span>ยังไม่ใช้ในโครงสร้าง</span><strong>{positionTitles.value.filter((item: any) => item.isUnassigned).length}</strong></div>
              </div>
              <div class="position-catalog-toolbar">
                <input
                  class="inp position-catalog-search"
                  value={positionCatalogSearch.value}
                  onInput={(event: any) => setPositionCatalogSearch(event.target.value)}
                  placeholder="ค้นหาชื่อตำแหน่ง..."
                  aria-label="ค้นหาชื่อตำแหน่ง"
                />
                <select class="sel" value={positionCatalogWorkline.value} onChange={(event: any) => setPositionCatalogWorkline(event.target.value)} aria-label="กรองสายงาน">
                  <option value="all">ทุกสายงาน</option>
                  {catalogWorklines().map((item: any) => <option key={item.id} value={String(item.id)}>{item.name}</option>)}
                  <option value="unbound">ยังไม่ผูกสายงาน</option>
                </select>
                <select class="sel" value={positionCatalogSource.value} onChange={(event: any) => setPositionCatalogSource(event.target.value)} aria-label="กรองที่มา">
                  <option value="all">ทุกที่มา</option>
                  <option value="sso">SSO</option>
                  <option value="manual">กรอกเอง</option>
                </select>
                <select class="sel" value={positionCatalogUsage.value} onChange={(event: any) => setPositionCatalogUsage(event.target.value)} aria-label="กรองการใช้งาน">
                  <option value="all">ทุกสถานะ</option>
                  <option value="used">ใช้ในโครงสร้างแล้ว</option>
                  <option value="unused">ยังไม่ใช้</option>
                </select>
              </div>
              <div class="position-catalog-table">
                <div class="position-catalog-head"><span>ตำแหน่ง</span><span>สายงาน</span><span>ที่มา</span><span>สถานะ</span><span>จัดการ</span></div>
                {filteredPositionTitles().map((item: any) =>
                  <div key={item.id} class="position-catalog-row">
                    <div><strong class="position-catalog-name">{item.name}</strong>{!item.worklineId && <button class="btn-link" type="button" onClick={() => {
                      setAddItemData({category: "position-title-workline", name: item.name, worklineId: "", positionTitleIdForWorkline: item.id}); setShowAddModal(true);
                    }}>กำหนดสายงาน</button>}</div>
                    <span>{item.worklineName}</span>
                    <span class={`source-chip ${item.source === "sso" ? "sso" : "manual"}`}>{item.source === "sso" ? "SSO" : "กรอกเอง"}</span>
                    <span class={`source-chip ${item.isUnassigned ? "pending" : "ready"}`}>{item.isUnassigned ? "ยังไม่ใช้" : item.isWorklinePosition ? "ใช้ระดับสายงาน" : `ใช้แล้ว ${item.placementCount} จุด`}</span>
                    <div class="flex g8"><button class="btn-link" type="button" onClick={() => editCatalogPosition(item)} aria-label={`แก้ไขตำแหน่ง ${item.name}`}>แก้ไข</button><button class="btn-link" type="button" onClick={() => deleteCatalogPosition(item)} aria-label={`ลบตำแหน่ง ${item.name}`}>ลบ</button></div>
                  </div>
                )}
                {!filteredPositionTitles().length && <div class="position-catalog-empty">ไม่พบตำแหน่งที่ตรงกับตัวกรอง</div>}
              </div>
            </div> :
          activeTab.value === "dept" ?
          <div class="structure-pane">
              <div class="structure-heading">กลุ่มงาน</div>
              <div class="structure-stack">
                {worklines.length === 0 &&
                  <div class="structure-empty">ยังไม่มีข้อมูลสายงานและกลุ่มงาน</div>
                }
                {worklines.includes("สายงานบริหาร") &&
                <section class="structure-section">
                  <div class="structure-section-head">
                    <div class="fw7 fs14 text-navy">สายงานบริหาร</div>
                    <button class="btn btn-s btn-sm" onClick={() => {setAddItemData({ category: "dept", type: "3", name: "", parent: "", grandparent: "" });setShowAddModal(true);}}>+ เพิ่มกลุ่มงาน</button>
                  </div>
                  <div class="structure-grid">
                    {adminDepts.map((item) =>
                  <div key={item} class="structure-item group">
                        <div class="flex flex-col g4 overflow-hidden">
                          <span class="fs13 fw7 text-gray-800">{item}</span>
                        </div>
                        <button class="btn-link opacity-0 group-hover:opacity-100" style={{ fontSize: '12px' }} onClick={() => startEdit("admin-dept", item)}>✎</button>
                      </div>
                  )}
                    {adminDepts.length === 0 && <div class="structure-empty">ยังไม่มีกลุ่มงานในสายงานบริหาร</div>}
                  </div>
                </section>
                }
                {worklines.includes("สายวิชาการ") &&
                <section class="structure-section">
                  <div class="structure-section-head">
                    <div class="fw7 fs14 text-navy">สายวิชาการ</div>
                    <button class="btn btn-s btn-sm" onClick={() => {setAddItemData({ category: "dept", type: "1", name: "", parent: "", grandparent: "" });setShowAddModal(true);}}>+ เพิ่มกลุ่มงาน</button>
                  </div>
                  <div class="structure-grid">
                    {academicDepts.map((item) =>
                  <div key={item} class="structure-item group">
                        <div class="flex flex-col g4 overflow-hidden">
                          <span class="fs13 fw7 text-gray-800">{item}</span>
                        </div>
                        <button class="btn-link opacity-0 group-hover:opacity-100" style={{ fontSize: '12px' }} onClick={() => startEdit("academic-dept", item)}>✎</button>
                      </div>
                  )}
                    {academicDepts.length === 0 && <div class="structure-empty">ยังไม่มีกลุ่มงานในสายวิชาการ</div>}
                  </div>
                </section>
                }
                {worklines.includes("สายสนับสนุน") && supportDepts.map((item) =>
              <section key={item} class="structure-section">
                    <div class="structure-section-head">
                      <div class="fw7 fs14 text-navy">{item}</div>
                      <span class="fs11 muted">{(supportPositionGroups[item] || []).length} ตำแหน่ง</span>
                    </div>
                    <div class="structure-grid">
                      {(supportPositionGroups[item] || []).map((position) =>
                  <div key={position} class="structure-item">
                          <span class="fs12 fw6 text-gray-700">{position}</span>
                        </div>
                  )}
                      {(supportPositionGroups[item] || []).length === 0 &&
                  <div class="structure-empty">ยังไม่มีตำแหน่งในกลุ่มงานนี้</div>
                  }
                    </div>
                  </section>
              )}
                {worklines.includes("สายสนับสนุน") && supportDepts.length === 0 &&
                  <div class="structure-empty">ยังไม่มีกลุ่มงานในสายสนับสนุน</div>
                }
              </div>
            </div> :

          activeTab.value === "pos" ?
          (() => {
            const selectedWorkline = activeLevelWorkline.value && worklines.includes(activeLevelWorkline.value)
              ? activeLevelWorkline.value
              : worklines[0] || "";
            const directLevels = selectedWorkline ? levelItemsForWorkline(selectedWorkline) : [];
            const sortedDirectLevels = sortedLevelItemsForWorkline(selectedWorkline, directLevels);
            const matrixRows = sortedDirectLevels.map((name) => ({ name }));
            const presetWorklines = worklines.filter((wl) => ["สนับสนุน", "วิชาการ"].includes(normalizeWorklineName(wl)));
            const newPresetNames = new Set(presetSources.value.flatMap((source) => levelItemsForWorkline(source)).filter((name) => !directLevels.includes(name)));

            return (
              <div class="structure-pane level-redesign">
                <div class="level-page-head">
	                  <div>
	                    <div class="structure-heading">ระดับตำแหน่ง</div>
	                    <div class="level-page-copy">
	                      เลือกสายงาน แล้วจัดการระดับตำแหน่งที่ใช้ร่วมกันทั้งสายงาน
	                    </div>
	                  </div>
                  {selectedWorkline &&
                    <button class="btn btn-p btn-sm" onClick={() => {setAddItemData({ category: "rank", type: "", name: "", expectedLevel: "1", worklineName: selectedWorkline, parent: "", grandparent: "" });setShowAddModal(true);}}>+ เพิ่มระดับตำแหน่ง</button>
                  }
                </div>

                {worklines.length === 0 ?
                  <div class="structure-empty">ยังไม่มีข้อมูลสายงาน</div> :
                  <div class="level-layout">
                    <aside class="level-sidebar">
                      <div class="level-sidebar-title">สายงาน</div>
                      <div class="level-nav-list">
                        {worklines.map((wl) => {
                          const isActive = wl === selectedWorkline;
                          return (
                            <button key={wl} type="button" disabled={presetSaving.value} class={`level-nav-item ${isActive ? "active" : ""}`} onClick={() => { setActiveLevelWorkline(wl); presetSources.value = []; presetError.value = ""; }}>
                              <span>
                                <strong>{wl}</strong>
                              </span>
                            </button>
                          );
                        })}
                      </div>
                    </aside>

                    <section class="level-workspace">
                      <div class="level-workspace-head">
	                        <div>
	                          <div class="level-kicker">กำลังจัดการ</div>
	                          <div class="level-workline-title">{selectedWorkline}{normalizeWorklineName(selectedWorkline) === "บริหาร" ? " / ผู้อำนวยการ" : ""}</div>
	                        </div>
	                      </div>

                      {normalizeWorklineName(selectedWorkline) === "บริหาร" && <section class="level-presets" aria-labelledby="level-presets-title">
                        <header class="level-presets-heading">
                          <h3 id="level-presets-title">เพิ่มระดับจากสายงานอื่น</h3>
                          <p>เลือกสายงานเพื่อดูพรีเซต แล้วเพิ่มระดับที่ต้องการใช้</p>
                        </header>
                        <div class="level-presets-grid">
                        {presetWorklines.map((source, sourceIndex) => {
                          const checked = presetSources.value.includes(source);
                          const names = sortedLevelItemsForWorkline(source, levelItemsForWorkline(source));
                          const newCount = names.filter((name) => !directLevels.includes(name)).length;
                          return <div key={source} class={`level-preset-source ${checked ? "is-selected" : ""}`}>
                            <label class="level-preset-label">
                              <input type="checkbox" checked={checked} aria-controls={`level-preset-list-${sourceIndex}`} aria-expanded={checked} disabled={presetSaving.value || !names.length} onChange={(event) => {
                                presetSources.value = (event.target as HTMLInputElement).checked ? [...presetSources.value, source] : presetSources.value.filter((name) => name !== source);
                                presetError.value = "";
                              }} />
                              <span class="level-preset-source-title"><strong>{source}</strong><small>{names.length ? `${names.length} ระดับ · เพิ่มใหม่ได้ ${newCount} ระดับ` : "ยังไม่มีระดับตำแหน่ง"}</small></span>
                              <span class="level-preset-selection" aria-hidden="true">{checked ? "เลือกแล้ว" : "เลือกใช้"}</span>
                            </label>
                            {checked && <ul id={`level-preset-list-${sourceIndex}`} class="level-preset-preview">{names.map((name) => {
                              const exists = directLevels.includes(name);
                              const expected = expectedLevelForItem(source, name);
                              return <li key={name} class={exists ? "is-existing" : ""}>
                                <span class="level-preset-name">{name}</span>
                                <span class={`level-preset-status ${exists ? "is-existing" : expected ? "is-new" : "is-unset"}`}>{exists ? "มีอยู่แล้ว" : expected ? `Level ${expected}` : "ยังไม่ตั้งค่า"}</span>
                              </li>;
                            })}</ul>}
                          </div>;
                        })}
                        </div>
                        {presetError.value && <p class="level-preset-error" role="alert">{presetError.value}</p>}
                        <footer class="level-presets-footer">
                          <div class="level-presets-summary" aria-live="polite">
                            <strong>{presetSources.value.length ? newPresetNames.size ? `พร้อมเพิ่ม ${newPresetNames.size} ระดับ` : "มีระดับที่เลือกครบแล้ว" : "ยังไม่ได้เลือกพรีเซต"}</strong>
                            <span>คงระดับและค่าความคาดหวังเดิมไว้ · เพิ่มระดับเองได้ตามปกติ</span>
                          </div>
                          <button type="button" class="btn btn-p" disabled={presetSaving.value || !newPresetNames.size} onClick={() => importLevelPresets(selectedWorkline)}>{presetSaving.value ? "กำลังเพิ่ม..." : newPresetNames.size ? `เพิ่ม ${newPresetNames.size} ระดับ` : "เพิ่มระดับที่เลือก"}</button>
                        </footer>
                      </section>}
                      <div class="level-panel-grid">
                        <div class="level-panel main-level-panel">
                          <div class="level-panel-head">
                            <div>
                              <div class="level-panel-title">ระดับตำแหน่งของสายงาน</div>
                              {!directLevels.length && <div class="muted fs12">ยังไม่มีระดับตำแหน่งของสายงานนี้</div>}
                            </div>
                          </div>
                          {matrixRows.length > 0 ?
                            <div class="level-matrix compact-level-matrix" role="table">
                              <div class="level-matrix-head" role="row">
                                <div role="columnheader">ระดับตำแหน่ง</div>
                                <div role="columnheader">ระดับความคาดหวัง</div>
                                <div role="columnheader"></div>
                              </div>
                              {matrixRows.map((row) => {
                                const expectedLevel = expectedLevelForItem(selectedWorkline, row.name);
                                return (
                                  <div key={`level-${row.name}`} class="level-matrix-row" role="row">
                                    <div class="level-name-cell" role="cell">
                                      <div class="level-name-text">{row.name}</div>
                                    </div>
                                    <div role="cell">
                                      {expectedLevel ?
                                        <span class={`level-pill level-${expectedLevel}`}>Level {expectedLevel}</span> :
                                        <span class="level-pill unset">ยังไม่ตั้งค่า</span>
                                      }
                                    </div>
                                    <div class="level-action-cell" role="cell">
                                      <button class="btn btn-s btn-sm" type="button" onClick={() => startEdit("rank", row.name, { parent: selectedWorkline })}>แก้ไข</button>
                                    </div>
                                  </div>
                                );
                              })}
                            </div> :
                            <div class="structure-empty">ยังไม่มีระดับตำแหน่งใน{selectedWorkline} กด “เพิ่มระดับตำแหน่ง” เพื่อสร้างรายการ</div>
                          }
                        </div>
                      </div>
                    </section>
                  </div>
                }
              </div>
            );
          })() :

          <div class="structure-pane">
              <div class="structure-heading">ประเภทสมรรถนะ</div>
              <div class="structure-stack comp-stack">
              <section class="structure-section comp-section-card">
                <div class="structure-section-head">
                  <div class="fw7 fs14 text-navy">หมวดหมู่สมรรถนะ</div>
                  <button class="btn btn-s btn-sm" onClick={() => {setAddItemData({ category: "comp", type: "1", name: "", fullName: "", desc: "", parent: "", grandparent: "" });setShowAddModal(true);}}>+ เพิ่มประเภท</button>
                </div>
                <div class="structure-grid">
                  {competencyTypeList.value.map((item) =>
                <div key={getCompetencyTypeCode(item)} class="structure-item group competency-type-item">
                      <div style={{ minWidth: 0 }}>
                        <div class="fs13 fw7 text-gray-800 truncate">{getCompetencyTypeCode(item)}</div>
                        <div class="muted fs12 truncate">{getCompetencyTypeFullName(item) || "-"}</div>
                        <div class="muted fs11 competency-type-desc">{getCompetencyTypeDesc(item) || "-"}</div>
                      </div>
                      <button class="btn-link opacity-0 group-hover:opacity-100" style={{ fontSize: '12px' }} onClick={() => startEdit("comp-type", getCompetencyTypeCode(item), { item })}>✎</button>
                    </div>
                )}
                  {competencyTypeList.value.length === 0 && <div class="structure-empty">ยังไม่มีข้อมูล</div>}
                </div>
              </section>
              </div>
            </div>
          }
        </div>
      </div>

      {showAddModal.value &&
      <div class="mo">
          <div
            class={`mo-box anim-fade-in ${isOrganizationPositionModal() ? "organization-position-modal" : ""}`}
            style={{
              width: isOrganizationPositionModal() ? "840px" : "450px",
              maxWidth: "calc(100vw - 32px)"
            }}
          >
            <div class="mo-h">
              <div class="fw8">{getAddModalCopy().title}</div>
              <button class="btn btn-s btn-sm" type="button" onClick={() => setShowAddModal(false)}>✕</button>
            </div>
            <div class="mo-b">
              {isOrganizationPositionModal() &&
                <div class="modal-unit-positions" aria-label={isFamilyPositionModal() ? "ตำแหน่งในภาควิชา/หน่วยงานนี้" : "ตำแหน่งในหน่วยนี้"}>
                  <div class="modal-unit-positions-head">
                    <span>{isFamilyPositionModal() ? "ตำแหน่งในภาควิชา/หน่วยงานนี้" : "ตำแหน่งในหน่วยนี้"}</span>
                    <small>{(addItemData.value.existingPositions || []).length} ตำแหน่ง</small>
                  </div>
                  {(addItemData.value.existingPositions || []).length > 0 ?
                    <div class="modal-unit-position-list">
                      {(addItemData.value.existingPositions || []).map((position: string) =>
                        <span key={position} class="modal-unit-position-chip">
                          <span>{position}</span>
                          <button
                            type="button"
                            class="modal-unit-position-remove"
                            disabled={Boolean(deletingPositionName.value)}
                            aria-label={`ลบตำแหน่ง ${position}`}
                            title={`นำ ${position} ออกจาก${isFamilyPositionModal() ? "ภาควิชา/หน่วยงานนี้" : "หน่วยนี้"}`}
                            onClick={() => removePositionFromCurrentScope(position)}
                          >
                            {deletingPositionName.value === position ? "…" : "×"}
                          </button>
                        </span>
                      )}
                    </div> :
                    <div class="modal-unit-position-empty">{isFamilyPositionModal() ? "ภาควิชา/หน่วยงานนี้ยังไม่มีตำแหน่ง" : "หน่วยนี้ยังไม่มีตำแหน่ง"}</div>
                  }
                </div>
              }
              <div class="fg">
                <label class="lbl fw8" style={{ color: "var(--navy)" }}>{getAddModalCopy().label}</label>
                {(["pos", "support-unit-position", "workline-position"].includes(addItemData.value.category)) ?
                <select
                  class="sel"
                  value={addItemData.value.positionTitleId || ""}
                  onChange={(e) => {
                    const selected = positionTitles.value.find((item: any) => String(item.id) === String(e.target.value));
                    setAddItemData({ ...addItemData.value, positionTitleId: e.target.value, name: selected?.name || "" });
                  }}
                  disabled={isSavingAddItem.value}
                  autoFocus
                >
                  <option value="">เลือกจากตำแหน่งทั้งหมด</option>
                  {catalogOptionsForAdd().map((item: any) => {
                    const isAlreadyInUnit = addItemData.value.category === "workline-position" ? item.isWorklinePosition :
                      (isOrganizationPositionModal() && (addItemData.value.existingPositions || []).includes(item.name));
                    return <option key={item.id} value={String(item.id)} disabled={isAlreadyInUnit}>{item.name}{isAlreadyInUnit ? " — เพิ่มแล้ว" : ""}</option>;
                  })}
                </select> :
                <input
                  ref={addNameInput}
                  class="inp"
                  value={addItemData.value.name}
                  readOnly={addItemData.value.category === "position-title-workline"}
                  onChange={(e) => setAddItemData({ ...addItemData.value, name: e.target.value })}
                  onKeydown={(e) => {
                    if (e.key === "Enter") {
                      e.preventDefault();
                      saveAddItem();
                    }
                  }}
                  disabled={isSavingAddItem.value}
                  placeholder="กรอกชื่อที่ต้องการ..."
                  autoFocus
                />
                }
              </div>
              {["position-title", "position-title-workline"].includes(addItemData.value.category) &&
                <div class="fg">
                  <label class="lbl fw8">สายงาน</label>
                  <select class="sel" value={addItemData.value.worklineId} onChange={(e) => setAddItemData({ ...addItemData.value, worklineId: e.target.value })}>
                    <option value="">เลือกสายงานจากแผนผังองค์กร</option>
                    {catalogWorklines().map((item: any) => <option key={item.id} value={String(item.id)}>{item.name}</option>)}
                  </select>
                </div>
              }
              {addItemData.value.category === "comp" &&
            <>
                <div class="fg">
                  <label class="lbl fw8" style={{ color: "var(--navy)" }}>ชื่อเต็มประเภทสมรรถนะ</label>
                  <input class="inp" value={addItemData.value.fullName} onChange={(e) => setAddItemData({ ...addItemData.value, fullName: e.target.value })} placeholder="กรอกชื่อเต็มประเภทสมรรถนะ" />
                </div>
                <div class="fg">
                  <label class="lbl fw8" style={{ color: "var(--navy)" }}>รายละเอียดประเภทสมรรถนะ</label>
                  <textarea class="ta" rows={3} value={addItemData.value.desc} onChange={(e) => setAddItemData({ ...addItemData.value, desc: e.target.value })} placeholder="อธิบายความหมายและขอบเขตของประเภทสมรรถนะนี้..." />
                </div>
              </>
            }
              {addItemData.value.category === "rank" &&
            <div class="fg">
                  <label class="lbl fw8" style={{ color: "var(--navy)" }}>เทียบเท่าระดับความชำนาญ</label>
                  <select class="sel" value={addItemData.value.expectedLevel || "1"} onChange={(e) => setAddItemData({ ...addItemData.value, expectedLevel: e.target.value })}>
                    {[1, 2, 3, 4, 5].map((level) =>
                                      <option key={level} value={String(level)}>Level {level}</option>
                    )}
                  </select>
                  <div class="level-help-text">
                    หมายเหตุ: การเลือกระดับ Level (1-5) ในส่วนนี้ ระบบจะนำไปใช้เป็นระดับความคาดหวังพื้นฐานสำหรับบุคลากรในระดับตำแหน่งนี้โดยอัตโนมัติ
                  </div>
                </div>
            }

              <div class="add-modal-actions">
                <button class="btn btn-s" type="button" onClick={() => setShowAddModal(false)}>ยกเลิก</button>
                <button class="btn btn-p add-modal-submit" type="button" disabled={isSavingAddItem.value} onClick={saveAddItem}>
                  {addItemData.value.category === "position-title-edit"
                    ? (isSavingAddItem.value ? "กำลังบันทึก..." : "บันทึกการแก้ไข")
                    : (isSavingAddItem.value ? "กำลังเพิ่ม..." : "เพิ่มรายการ")}
                </button>
              </div>
            </div>
          </div>
        </div>
      }

      {editingItem.value &&
      <div class="mo">
          <div class="mo-box anim-fade-in" style={{ width: "400px" }}>
            <div class="mo-h">
              <div class="fw8">แก้ไขข้อมูลรายการ</div>
              <button class="btn btn-s btn-sm" onClick={() => setEditingId(null)}>✕</button>
            </div>
            <div class="mo-b">
              <div class="fg">
                <label class="lbl">{editingItem.value.type === "comp-type" ? "รหัสประเภทสมรรถนะ" : "ชื่อปัจจุบัน"}: <span class="muted">{editingItem.value.oldName}</span></label>
                <input class="inp" value={newValue.value} onChange={(e) => setNewValue(e.target.value)} placeholder="กรอกชื่อใหม่..." autoFocus />
              </div>
              {editingItem.value.type === "comp-type" &&
            <>
                <div class="fg">
                  <label class="lbl">ชื่อเต็มประเภทสมรรถนะ</label>
                  <input class="inp" value={editFullName.value} onChange={(e) => setEditFullName(e.target.value)} placeholder="กรอกชื่อเต็มประเภทสมรรถนะ" />
                </div>
                <div class="fg">
                  <label class="lbl">รายละเอียดประเภทสมรรถนะ</label>
                  <textarea class="ta" rows={3} value={editDesc.value} onChange={(e) => setEditDesc(e.target.value)} placeholder="อธิบายความหมายและขอบเขตของประเภทสมรรถนะนี้..." />
                </div>
              </>
            }
              {(editingItem.value.type === "rank" || editingItem.value.type === "academic-rank" || editingItem.value.type === "support-rank") &&
            <div class="fg">
                <label class="lbl">เทียบเท่าระดับความชำนาญ</label>
                <select class="sel" value={editExpectedLevel.value} onChange={(e) => setEditExpectedLevel(e.target.value)}>
                  {[1, 2, 3, 4, 5].map((level) =>
                    <option key={level} value={String(level)}>Level {level}</option>
                  )}
                </select>
                <div class="level-help-text">
                  หมายเหตุ: การเลือกระดับ Level (1-5) ในส่วนนี้ ระบบจะนำไปใช้เป็นระดับความคาดหวังพื้นฐานสำหรับบุคลากรในระดับตำแหน่งนี้โดยอัตโนมัติ
                </div>
              </div>
            }
              <div style={{ display: "flex", gap: "8px", marginTop: "24px", justifyContent: "space-between" }}>
                <button class="btn btn-r" style={{ background: '#fee2e2', color: '#ef4444', border: '1px solid #fecaca' }} onClick={() => deleteItem()}> ลบรายการนี้</button>
                <div class="flex g8">
                  <button class="btn btn-s" onClick={() => setEditingId(null)}>ยกเลิก</button>
                  <button class="btn btn-p" onClick={saveEdit}> บันทึก</button>
                </div>
              </div>
            </div>
          </div>
        </div>
      }

      <style>{`
        .structure-tabs { display: flex; gap: 4px; padding: 4px; width: fit-content; max-width: 100%; overflow-x: auto; border: 1px solid var(--border); border-radius: var(--r); background: #fff; }
        .structure-tab { flex: 0 0 auto; border: 0; border-radius: 6px; background: transparent; color: var(--text2); cursor: pointer; font-size: 13px; font-weight: 600; padding: 8px 12px; }
        .structure-tab.active { background: var(--blue); color: #fff; }
        .level-presets { min-width: 0; overflow: hidden; border: 1px solid #dce1e7; border-radius: 10px; background: #fff; color: #26313d; }
        .level-presets-heading { padding: 20px 20px 16px; }
        .level-presets-heading h3 { margin: 0; font-size: 15px; font-weight: 700; line-height: 1.5; }
        .level-presets-heading p { margin: 4px 0 0; color: #626d7b; font-size: 13px; line-height: 1.6; }
        .level-presets-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; padding: 0 20px 20px; align-items: start; }
        .level-preset-source { min-width: 0; border: 1px solid #dce1e7; border-radius: 8px; overflow: hidden; transition: border-color .15s ease; }
        .level-preset-source:hover { border-color: #adb5c0; }
        .level-preset-source.is-selected { border-color: #c94329; }
        .level-preset-label { display: flex; align-items: center; gap: 10px; min-height: 76px; padding: 14px; cursor: pointer; background: #fafbfc; }
        .is-selected > .level-preset-label { background: #fff7f4; }
        .level-preset-label input[type="checkbox"] { flex: 0 0 18px; width: 18px; height: 18px; margin: 0; accent-color: #c94329; border-radius: 4px; color: #c94329; cursor: pointer; }
        .level-preset-label input:focus-visible { outline: 2px solid #c94329; outline-offset: 4px; }
        .level-preset-label:has(input:disabled) { cursor: default; }
        .level-preset-source-title { display: grid; gap: 3px; min-width: 0; }
        .level-preset-source-title strong { font-size: 14px; font-weight: 700; }
        .level-preset-source-title small { font-size: 13px; line-height: 1.5; color: #626d7b; }
        .level-preset-selection { margin-left: auto; flex-shrink: 0; font-size: 13px; color: #626d7b; }
        .is-selected .level-preset-selection { color: #a33722; font-weight: 600; }
        .level-preset-preview { list-style: none; margin: 0; padding: 0 14px; border-top: 1px solid #e8e3df; }
        .level-preset-preview li { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: 10px; min-height: 49px; padding: 10px 0; border-bottom: 1px solid #edf0f3; font-size: 13px; line-height: 1.6; }
        .level-preset-preview li:last-child { border-bottom: 0; }
        .level-preset-name { overflow-wrap: anywhere; }
        .level-preset-preview li.is-existing .level-preset-name { color: #626d7b; }
        .level-preset-status { padding: 2px 8px; border-radius: 5px; white-space: nowrap; font-size: 13px; font-variant-numeric: tabular-nums; }
        .level-preset-status.is-new { color: #a33722; background: #fff1eb; font-weight: 600; }
        .level-preset-status.is-existing, .level-preset-status.is-unset { color: #626d7b; background: #f2f4f6; }
        .level-presets-footer { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px; padding: 16px 20px; border-top: 1px solid #e6e9ed; background: #fafbfc; }
        .level-presets-summary { display: grid; gap: 3px; }
        .level-presets-summary strong { font-size: 13px; font-weight: 600; }
        .level-presets-summary span { font-size: 13px; line-height: 1.6; color: #626d7b; }
        .level-presets-footer .btn { min-height: 42px; flex-shrink: 0; transition: transform .15s ease, background .15s ease; }
        .level-presets-footer .btn:hover:not(:disabled) { transform: translateY(-1px); }
        .level-presets-footer .btn:active:not(:disabled) { transform: translateY(0); }
        .level-presets-footer .btn:focus-visible { outline: 2px solid #c94329; outline-offset: 3px; }
        .level-preset-error { margin: 0 20px 16px; padding: 10px 12px; border-radius: 6px; background: #fff1ee; color: #a33722; font-size: 13px; }
        @media (max-width: 900px) {
          .level-presets-grid { grid-template-columns: minmax(0, 1fr); }
        }
        @media (max-width: 480px) {
          .level-presets-heading { padding: 16px 14px 12px; }
          .level-presets-grid { padding: 0 14px 14px; gap: 10px; }
          .level-preset-label { padding: 12px; }
          .level-preset-selection { display: none; }
          .level-presets-footer { padding: 14px; gap: 12px; }
          .level-presets-footer .btn { width: 100%; min-height: 44px; }
        }
        @media (prefers-reduced-motion: reduce) {
          .level-presets *, .level-presets-footer .btn { transition: none; transform: none; }
        }
        .structure-shell { min-height: 400px; overflow: hidden; border: 1px solid var(--border); border-radius: var(--r); background: #fff; }
        .structure-shell.workline-shell,
        .structure-shell.catalog-shell,
        .structure-shell.level-shell,
        .structure-shell.comp-shell { min-height: 0; overflow: visible; border: 0; background: transparent; }
        .structure-shell.workline-shell .structure-pane,
        .structure-shell.catalog-shell .structure-pane,
        .structure-shell.level-shell .structure-pane,
        .structure-shell.comp-shell .structure-pane { padding: 0; }
        .structure-pane { padding: 20px; }
        .structure-heading { color: var(--text); font-size: 18px; font-weight: 850; letter-spacing: -0.01em; }
        .workline-page-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 24px; margin-bottom: 16px; }
        .workline-page-head p { margin: 5px 0 0; color: var(--text3); font-size: 12px; }
        .management-workline-positions { display: grid; gap: 10px; margin-bottom: 14px; padding: 14px; border: 1px solid #dbe5f1; border-radius: 8px; background: #fbfdff; }
        .management-workline-positions > .flex { flex-wrap: wrap; justify-content: space-between; align-items: center; }
        .management-workline-positions p { margin: 4px 0; }
        .position-catalog-overview { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin-bottom: 12px; }
        .position-catalog-overview > div { display: flex; align-items: center; justify-content: space-between; gap: 12px; min-height: 54px; padding: 10px 14px; border: 1px solid oklch(90% .012 250); border-radius: 9px; background: oklch(98.5% .006 250); }
        .position-catalog-overview span { color: oklch(52% .02 250); font-size: 11px; font-weight: 700; }
        .position-catalog-overview strong { color: oklch(31% .03 250); font-size: 20px; font-weight: 850; }
        .position-catalog-overview .attention { border-color: oklch(89% .035 55); background: oklch(97% .025 55); }
        .position-catalog-overview .attention strong { color: oklch(48% .14 45); }
        .position-catalog-toolbar { display: grid; grid-template-columns: minmax(240px, 1fr) repeat(3, minmax(150px, 190px)); gap: 8px; margin-bottom: 12px; }
        .position-catalog-toolbar .inp, .position-catalog-toolbar .sel { min-height: 40px; margin: 0; background-color: oklch(99% .003 250); font-size: 12px; }
        .position-catalog-table { overflow: hidden; border: 1px solid oklch(88% .014 250); border-radius: 10px; background: oklch(99.5% .002 250); }
        .position-catalog-head, .position-catalog-row { display: grid; grid-template-columns: minmax(220px, 1.7fr) minmax(120px, .8fr) minmax(75px, .45fr) minmax(100px, .7fr) minmax(95px, .5fr); align-items: center; gap: 12px; padding: 13px 18px; }
        .position-catalog-head { border-bottom: 1px solid oklch(88% .014 250); background: oklch(96.5% .009 250); color: oklch(53% .02 250); font-size: 11px; font-weight: 800; letter-spacing: .01em; }
        .position-catalog-row { min-height: 58px; border-bottom: 1px solid oklch(92% .009 250); color: oklch(43% .025 250); font-size: 12px; transition: background 140ms ease-out; }
        .position-catalog-row:hover { background: oklch(98% .009 245); }
        .position-catalog-row:last-child { border-bottom: 0; }
        .position-catalog-name { color: oklch(31% .03 250); font-size: 13px; font-weight: 800; }
        .position-catalog-empty { padding: 34px 18px; color: oklch(57% .018 250); font-size: 12px; text-align: center; }
        .source-chip { justify-self: start; padding: 5px 8px; border-radius: 999px; background: #f1f5f9; color: #475569; font-size: 10px; font-weight: 800; }
        .source-chip.sso { background: #eff6ff; color: #1d4ed8; }
        .source-chip.pending { background: #fff7ed; color: #c2410c; }
        .source-chip.ready { background: #ecfdf5; color: #047857; }
        .structure-note { display: grid; gap: 4px; margin-bottom: 14px; padding: 12px 14px; border: 1px solid var(--blue-md); border-radius: 8px; background: var(--blue-lt); color: var(--text2); font-size: 12px; line-height: 1.55; }
        .add-modal-actions { display: flex; align-items: center; justify-content: flex-end; gap: 8px; margin-top: 24px; width: 100%; }
        .add-modal-actions .btn { flex: 0 0 auto; min-width: 96px; }
        .organization-position-modal .mo-h { padding: 18px 22px; }
        .organization-position-modal .mo-h > div { font-size: 19px; line-height: 1.35; }
        .organization-position-modal .mo-b { display: grid; gap: 18px; padding: 22px; }
        .organization-position-modal .fg { margin-bottom: 0; }
        .organization-position-modal .lbl { margin-bottom: 8px; font-size: 14px; }
        .organization-position-modal .sel { min-height: 48px; font-size: 15px; }
        .organization-position-modal .add-modal-actions { margin-top: 4px; }
        .organization-position-modal .add-modal-actions .btn { min-width: 118px; min-height: 44px; font-size: 14px; }
        .add-modal-submit { display: inline-flex !important; align-items: center; justify-content: center; min-width: 112px; background: var(--blue) !important; color: #fff !important; border-color: var(--blue) !important; opacity: 1 !important; visibility: visible !important; }
        .structure-note b { color: var(--blue); font-size: 13px; }
        .structure-stack { display: grid; gap: 0; }
        .structure-section { padding: 16px 0; border-top: 1px solid var(--border); }
        .structure-section:first-child { padding-top: 0; border-top: 0; }
        .workline-stack { gap: 18px; }
        .workline-section { overflow: hidden; padding: 0; border: 1px solid oklch(88% .015 250); border-radius: 12px; background: oklch(99.2% .004 250); box-shadow: 0 4px 18px oklch(30% .02 250 / .05); }
        .workline-stack .workline-section:first-child { padding-top: 18px; border-top: 1px solid var(--border); }
        .workline-stack .workline-section:first-child { padding-top: 0; }
        .workline-section .structure-section-head { min-height: 68px; margin: 0; padding: 14px 18px; border-bottom: 1px solid oklch(90% .012 250); background: oklch(97.5% .008 250); }
        .structure-section-title { display: flex; align-items: center; gap: 11px; }
        .structure-section-title > div { display: grid; gap: 2px; }
        .structure-section-title strong { color: oklch(28% .025 250); font-size: 15px; }
        .structure-section-title small { color: oklch(54% .02 250); font-size: 10px; font-weight: 700; }
        .workline-mark { width: 10px; height: 10px; border-radius: 50%; background: oklch(57% .12 245); box-shadow: 0 0 0 5px oklch(93% .025 245); }
        .workline-mark.support { background: oklch(58% .12 45); box-shadow: 0 0 0 5px oklch(94% .03 45); }
        .level-page-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 16px; }
        .level-page-copy { color: var(--text3); font-size: 13px; line-height: 1.55; max-width: 720px; }
        .level-redesign .level-page-head { margin-bottom: 14px; }
        .level-layout { display: grid; grid-template-columns: 260px minmax(0, 1fr); gap: 14px; align-items: start; }
        .level-sidebar { position: sticky; top: 12px; overflow: hidden; border: 1px solid #dbe5f1; border-radius: 10px; background: #fff; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04); }
        .level-sidebar-title { padding: 12px 14px; border-bottom: 1px solid #edf2f8; background: #fbfdff; color: var(--text3); font-size: 11px; font-weight: 900; letter-spacing: 0; text-transform: uppercase; }
        .level-nav-list { display: grid; gap: 8px; padding: 10px; }
        .level-nav-item { display: flex; align-items: center; justify-content: space-between; gap: 10px; width: 100%; min-height: 48px; padding: 10px 12px; border: 1px solid #e2ebf7; border-radius: 8px; background: #fff; color: var(--text2); cursor: pointer; text-align: left; transition: background 160ms ease, border-color 160ms ease, color 160ms ease, box-shadow 160ms ease; }
        .level-nav-item:hover { border-color: #bdd1f3; background: #fbfdff; }
        .level-nav-item.active { border-color: #9fc0fb; background: #fff; color: var(--navy); box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.08), 0 1px 3px rgba(15, 23, 42, 0.08); }
        .level-nav-item strong { display: block; color: inherit; font-size: 13px; font-weight: 850; line-height: 1.3; }
        .level-nav-item small { display: block; margin-top: 3px; color: var(--text3); font-size: 11px; font-weight: 750; line-height: 1.25; }
        .level-workspace { display: grid; gap: 12px; min-width: 0; }
        .level-workspace-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 14px 16px; border: 1px solid #dbe5f1; border-radius: 10px; background: #fff; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04); }
        .level-kicker { color: var(--text3); font-size: 11px; font-weight: 850; text-transform: uppercase; }
        .level-workline-title { margin-top: 2px; color: var(--navy); font-size: 20px; font-weight: 900; line-height: 1.2; }
        .level-panel-grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; align-items: start; }
        .level-panel { min-width: 0; border: 1px solid #dbe5f1; border-radius: 10px; background: #fff; overflow: hidden; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04); }
        .level-panel-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; min-height: 62px; padding: 13px 15px; border-bottom: 1px solid #edf2f8; background: #fbfdff; }
        .level-panel-title { color: var(--navy); font-size: 14px; font-weight: 900; }
        .compact-level-matrix { max-height: 520px; border: 0; border-radius: 0; }
        .compact-level-matrix .level-matrix-head { border-top: 0; }
        .compact-level-matrix .level-matrix-head,
        .compact-level-matrix .level-matrix-row { grid-template-columns: minmax(0, 1fr) 112px 68px; gap: 8px; }
        .compact-level-matrix .level-matrix-head { padding: 0 10px; }
        .compact-level-matrix .level-matrix-row { padding: 10px; }
        .compact-level-matrix .level-name-text { white-space: normal; overflow-wrap: anywhere; }
        .compact-level-matrix .level-action-cell .btn { min-width: 0; padding-left: 10px; padding-right: 10px; }
        .level-row-sub { margin-top: 3px; color: var(--text3); font-size: 11px; font-weight: 650; }
        .scoped-level-panel { max-height: 626px; display: flex; flex-direction: column; }
        .scoped-compact-list { display: grid; gap: 10px; padding: 10px; overflow: auto; background: #fbfdff; }
        .scoped-compact-card { overflow: hidden; border: 1px solid #dbe5f1; border-radius: 9px; background: #fff; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.035); }
        .scoped-compact-card[open] { border-color: #c8d9f2; background: #fff; }
        .scoped-compact-card summary { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: 10px; min-height: 54px; padding: 9px 11px; cursor: pointer; list-style: none; background: #f8fbff; }
        .scoped-compact-card summary::-webkit-details-marker { display: none; }
        .scoped-summary-main { display: grid; grid-template-columns: 18px minmax(0, 1fr); align-items: center; gap: 8px; min-width: 0; }
        .scoped-summary-actions { display: inline-flex; align-items: center; justify-content: flex-end; gap: 8px; min-width: 0; }
        .scoped-caret { display: inline-flex; align-items: center; justify-content: center; width: 18px; height: 18px; border-radius: 5px; color: var(--text3); font-size: 18px; line-height: 1; transform: rotate(0deg); transition: transform 160ms ease, background 160ms ease; }
        .scoped-compact-card[open] .scoped-caret { background: #eef4ff; color: var(--blue); transform: rotate(90deg); }
        .scoped-compact-card summary strong { display: block; overflow: hidden; color: var(--text); font-size: 13px; font-weight: 850; line-height: 1.3; text-overflow: ellipsis; white-space: nowrap; }
        .scoped-compact-card summary small { display: block; margin-top: 1px; color: var(--text3); font-size: 11px; font-weight: 750; line-height: 1.2; }
        .scope-status { display: inline-flex; align-items: center; justify-content: center; min-height: 26px; max-width: 176px; padding: 5px 9px; border: 1px solid #dbe5f1; border-radius: 999px; background: #f8fafc; color: var(--text3); font-size: 11px; font-weight: 850; line-height: 1.2; white-space: nowrap; }
        .scope-status.custom { border-color: #bfdbfe; background: #eff6ff; color: #1d4ed8; }
        .scope-status.shared { border-color: #d1fae5; background: #ecfdf5; color: #047857; }
        .scope-status.unset { border-style: dashed; background: #fbfdff; color: var(--text3); }
        .scoped-mini-rows { display: grid; border-top: 1px solid #e5edf7; background: #fff; }
        .scoped-mini-row { display: grid; grid-template-columns: minmax(0, 1fr) auto auto; align-items: center; gap: 8px; min-height: 44px; margin: 0 8px; padding: 7px 4px 7px 28px; border-top: 1px solid #f2f6fb; }
        .scoped-mini-row:first-child { border-top: 0; }
        .scoped-mini-row span:first-child { overflow: hidden; color: var(--text); font-size: 12px; font-weight: 800; text-overflow: ellipsis; white-space: nowrap; }
        .level-stack,
        .comp-stack { gap: 14px; }
        .level-section-card,
        .comp-section-card { padding: 18px; border: 1px solid var(--border); border-radius: var(--r); background: #fff; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04); }
        .level-stack .level-section-card:first-child,
        .comp-stack .comp-section-card:first-child { padding-top: 18px; border-top: 1px solid var(--border); }
        .level-section-card .structure-section-head,
        .comp-section-card .structure-section-head { margin-bottom: 14px; padding-bottom: 12px; border-bottom: 1px solid #e5edf7; }
        .structure-section-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 12px; }
        .structure-grid { display: grid; gap: 8px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 180px), 1fr)); }
        .structure-item { display: flex; align-items: center; justify-content: space-between; gap: 8px; min-height: 40px; padding: 9px 11px; border: 1px solid var(--border); border-radius: 7px; background: var(--bg); overflow: hidden; }
        .level-auto-note { display: grid; gap: 4px; margin-bottom: 22px; padding: 14px 16px; border: 1px solid #bfdbfe; border-radius: 8px; background: #eff6ff; }
        .level-section { padding: 18px 0; border-top: 1px solid var(--border); }
        .level-section:first-of-type { border-top: 0; }
        .level-head { margin-bottom: 12px; }
        .level-matrix { max-height: 430px; overflow-x: hidden; overflow-y: auto; border: 1px solid #dbe5f1; border-radius: 8px; background: #fff; }
        .level-matrix-head,
        .level-matrix-row { display: grid; grid-template-columns: minmax(220px, 1fr) minmax(150px, 220px) minmax(104px, 174px); align-items: center; gap: 14px; }
        .level-matrix-head { position: sticky; top: 0; z-index: 1; min-height: 38px; padding: 0 14px; border-bottom: 1px solid #eef2f7; background: #f8fafc; color: var(--text3); font-size: 11px; font-weight: 800; text-transform: uppercase; }
        .level-matrix-row { min-height: 58px; padding: 10px 14px; border-top: 1px solid #eef2f7; }
        .level-matrix-row:hover { background: #fbfdff; }
        .level-name-cell { min-width: 0; }
        .level-name-text { overflow: hidden; color: var(--text); font-size: 13px; font-weight: 800; text-overflow: ellipsis; white-space: nowrap; }
        .level-action-cell { display: flex; justify-content: flex-end; }
        .level-fallback-actions { display: flex; align-items: center; justify-content: flex-end; gap: 6px; }
        .level-danger-btn { color: #dc2626 !important; border-color: #fecaca !important; background: #fff7f7 !important; }
        .level-danger-btn:hover { background: #fee2e2 !important; }
        .level-pill { display: inline-flex; align-items: center; justify-content: center; min-width: 76px; border: 1px solid #d7e3f2; border-radius: 999px; background: #f8fafc; color: var(--text2); font-size: 12px; font-weight: 800; line-height: 1; padding: 8px 10px; white-space: nowrap; }
        .level-pill.level-1 { border-color: #c7d2fe; background: #eef2ff; color: #4338ca; }
        .level-pill.level-2 { border-color: #bae6fd; background: #f0f9ff; color: #0369a1; }
        .level-pill.level-3 { border-color: #99f6e4; background: #f0fdfa; color: #0f766e; }
        .level-pill.level-4 { border-color: #fed7aa; background: #fff7ed; color: #c2410c; }
        .level-pill.level-5 { border-color: #fecaca; background: #fef2f2; color: #b91c1c; }
        .level-pill.unset { border-style: dashed; background: #fbfdff; color: var(--text3); }
        .fallback-matrix { border-style: dashed; background: #fbfdff; }
        .fallback-row { background: #fbfdff; }
        .scoped-level-block { margin-top: 16px; padding-top: 14px; border-top: 1px solid #eef2f7; }
        .scoped-level-title { margin-bottom: 10px; color: var(--text2); font-size: 12px; font-weight: 800; text-transform: uppercase; }
        .scoped-level-stack { display: grid; gap: 12px; }
        .scoped-level-card { padding: 12px; border: 1px solid #e5edf7; border-radius: 8px; background: #fbfdff; }
        .scoped-level-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 10px; }
        .scoped-matrix { max-height: 300px; background: #fff; }
        .level-help-text { margin-top: 7px; border: 1px solid #dbeafe; border-radius: 7px; background: #eff6ff; color: var(--text2); font-size: 12px; line-height: 1.55; padding: 9px 10px; }
        .level-item.fallback { border-style: dashed; background: #fbfdff; color: var(--text3); }
        .competency-type-item { align-items: flex-start; min-height: 86px; }
        .competency-type-desc { display: -webkit-box; margin-top: 4px; overflow: hidden; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
        .support-chain-item { align-items: center; grid-column: span 2; }
        .support-chain-item .sel { max-width: 280px; }
        .support-unit-add { display: flex; gap: 8px; width: min(100%, 360px); }
        .support-work-grid { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 270px), 1fr)); }
        .support-work-card { display: grid; align-content: start; gap: 0; margin: 0 0 10px 28px; border: 1px solid oklch(90% .012 250); border-radius: 9px; background: oklch(99.5% .003 250); }
        .support-work-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; min-height: 54px; padding: 9px 12px; }
        .support-unit-list { display: grid; margin: 0 10px 10px 34px; border: 1px solid oklch(91% .01 250); border-radius: 8px; background: oklch(98.5% .006 250); }
        .support-unit-block { display: grid; gap: 0; border-top: 1px solid oklch(91% .01 250); }
        .support-unit-block:first-child { border-top: 0; }
        .structure-name { display: flex; align-items: center; gap: 10px; min-width: 0; }
        .structure-label { display: grid; gap: 2px; min-width: 0; }
        .structure-label strong { overflow: hidden; color: oklch(30% .022 250); font-size: 13px; text-overflow: ellipsis; white-space: nowrap; }
        .structure-label small { color: oklch(58% .018 250); font-size: 10px; font-weight: 650; }
        .structure-type-tag { flex: 0 0 auto; min-width: 46px; padding: 4px 8px; border-radius: 999px; background: oklch(92% .025 245); color: oklch(43% .07 245); font-size: 9px; font-weight: 850; text-align: center; }
        .structure-type-tag.academic { min-width: 56px; background: oklch(92% .025 245); color: oklch(43% .07 245); }
        .structure-type-tag.muted { background: oklch(94% .012 250); color: oklch(45% .025 250); }
        .structure-type-tag.quiet { background: oklch(95.5% .008 250); color: oklch(50% .02 250); }
        .structure-row-actions { display: flex; align-items: center; gap: 6px; }
        .compact-add { min-height: 34px; padding: 6px 10px; border: 1px solid oklch(87% .014 250); border-radius: 8px; background: oklch(99.5% .004 250); color: oklch(42% .035 250); cursor: pointer; font-size: 11px; font-weight: 750; transition: border-color 160ms ease-out, background 160ms ease-out, color 160ms ease-out; }
        .compact-add:hover { border-color: oklch(68% .12 35); color: oklch(49% .16 35); background: oklch(97% .025 35); }
        .compact-add.subtle { min-height: 30px; border-color: #d6dee8; background: #fff; }
        .compact-add:focus-visible { outline: 2px solid #d84a2f; outline-offset: 2px; }
        .inline-add-composer { display: grid; grid-template-columns: minmax(0, 1fr) auto auto; gap: 8px; align-items: center; padding: 10px; border: 1px solid #dbe5f1; border-radius: 8px; background: #f8fafc; }
        .support-unit-row { display: flex; align-items: center; justify-content: space-between; gap: 8px; min-height: 50px; padding: 8px 10px; color: var(--text); font-size: 13px; font-weight: 650; }
        .support-position-inline { display: flex; flex-wrap: wrap; gap: 6px; padding: 0 10px 10px 66px; }
        .support-position-chip { position: relative; padding: 6px 9px; border: 1px solid oklch(89% .012 250); border-radius: 7px; background: oklch(99% .004 250); color: oklch(43% .025 250); font-size: 10px; font-weight: 700; }
        .modal-unit-positions { display: grid; gap: 11px; padding: 15px 16px; border: 1px solid oklch(89% .014 250); border-radius: 9px; background: oklch(97.5% .008 250); }
        .modal-unit-positions-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; color: oklch(35% .025 250); font-size: 14px; font-weight: 800; }
        .modal-unit-positions-head small { color: oklch(55% .02 250); font-size: 12px; font-weight: 700; }
        .modal-unit-position-list { display: flex; flex-wrap: wrap; gap: 7px; max-height: 132px; overflow-y: auto; }
        .modal-unit-position-chip { display: inline-flex; align-items: center; gap: 7px; padding: 6px 6px 6px 10px; border: 1px solid oklch(87% .018 250); border-radius: 7px; background: oklch(99% .004 250); color: oklch(42% .03 250); font-size: 13px; font-weight: 700; }
        .modal-unit-position-remove { display: inline-grid; place-items: center; width: 24px; height: 24px; padding: 0; border: 0; border-radius: 6px; background: transparent; color: oklch(56% .035 250); cursor: pointer; font: inherit; font-size: 17px; line-height: 1; transition: background 140ms ease-out, color 140ms ease-out; }
        .modal-unit-position-remove:hover:not(:disabled) { background: oklch(94% .04 25); color: oklch(50% .18 25); }
        .modal-unit-position-remove:focus-visible { outline: 2px solid oklch(62% .16 25); outline-offset: 1px; }
        .modal-unit-position-remove:disabled { cursor: wait; opacity: .45; }
        .modal-unit-position-empty { padding: 7px 0 1px; color: oklch(58% .018 250); font-size: 13px; }
        .support-position-chip.removable-chip { display: inline-flex; align-items: center; gap: 6px; padding-right: 24px; }
        .support-position-chip.editable-chip { display: inline-flex; align-items: center; gap: 6px; padding-right: 24px; background: #fff; }
        .support-position-chip.editable-chip .btn-link { font-size: 12px; line-height: 1; }
        .organization-position { position: relative; padding-right: 34px; min-height: 34px; }
        .position-trash { position: absolute; right: 2px; bottom: 2px; width: 28px; height: 28px; display: inline-flex; align-items: center; justify-content: center; border: 0; border-radius: 5px; color: #dc2626; background: #fff; cursor: pointer; opacity: 0; pointer-events: none; transition: opacity 120ms ease; }
        .organization-position:hover .position-trash, .organization-position:focus-within .position-trash { opacity: 1; pointer-events: auto; }
        .position-trash:hover { background: #fee2e2; }
        .position-trash:focus-visible { outline: 2px solid #dc2626; outline-offset: 1px; }
        @media (hover: none) { .organization-position .position-trash { opacity: 1; pointer-events: auto; } }
        .chip-remove { position: absolute; top: -7px; right: -7px; display: inline-flex; align-items: center; justify-content: center; width: 18px; height: 18px; border: 1px solid #fecaca; border-radius: 999px; background: #fff; color: #dc2626; cursor: pointer; font-size: 13px; font-weight: 900; line-height: 1; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08); }
        .chip-remove:hover { background: #fee2e2; border-color: #fca5a5; }
        .support-head-select { display: grid; gap: 5px; }
        .support-add-card { min-height: 150px; border-style: dashed; background: #fbfdff; }
        .structure-empty { grid-column: 1 / -1; padding: 14px; border: 1px dashed var(--border); border-radius: 7px; color: var(--text3); font-size: 13px; text-align: center; }
        .academic-department-list { display: grid; gap: 10px; padding: 14px; }
        .academic-department-card { overflow: hidden; border: 1px solid oklch(89% .012 250); border-radius: 9px; background: oklch(99.5% .003 250); }
        .academic-department-row { display: flex; align-items: center; justify-content: space-between; min-height: 58px; padding: 10px 12px; color: var(--text); font-size: 13px; font-weight: 700; }
        .academic-position-list { display: flex; flex-wrap: wrap; gap: 7px; padding: 10px 12px 12px 68px; border-top: 1px solid oklch(91% .01 250); background: oklch(98.5% .006 250); }
        .academic-position-row { display: flex; align-items: center; justify-content: space-between; min-height: 36px; padding: 7px 10px; border: 1px solid #e3e9f1; border-radius: 7px; background: #fff; color: var(--text2); font-size: 12px; font-weight: 650; }
        .academic-position-empty { padding: 8px 10px; color: var(--text3); font-size: 12px; }
        .support-columns { display: grid; gap: 12px; padding: 14px; grid-template-columns: 1fr; }
        .support-group-more { justify-self: start; margin-top: 12px; border: 1px solid var(--border); border-radius: 7px; background: #fff; color: var(--blue); cursor: pointer; font-size: 12px; font-weight: 700; padding: 8px 10px; }
        .support-group-more:hover { border-color: var(--blue); background: var(--blue-lt); }
        .support-column { display: grid; align-content: start; padding: 0 12px 2px; border: 1px solid oklch(88% .015 250); border-radius: 10px; background: oklch(99.5% .003 250); }
        .support-column-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; min-height: 62px; padding: 9px 4px; }
        .support-position-list { display: grid; align-content: start; gap: 7px; }
        .support-more { justify-self: start; border: 0; background: transparent; color: var(--blue); cursor: pointer; font-size: 12px; font-weight: 700; padding: 0; }
        .support-add { min-height: 34px; border: 1px dashed var(--border); border-radius: 7px; background: transparent; color: var(--blue); cursor: pointer; font-size: 12px; font-weight: 700; }
        .support-add:hover { border-color: var(--blue); background: var(--blue-lt); }
        .tbl-mini { width: 100%; border-collapse: collapse; font-size: 13px; }
        .tbl-mini td { padding: 10px 12px; border-bottom: 1px solid #f1f5f9; color: var(--text2); }
        .tbl-mini tr:hover td { background: #f8fafc; color: var(--blue); }
        .btn-link { display: inline-grid; place-items: center; width: 34px; height: 34px; border: 1px solid transparent; border-radius: 8px; background: transparent; color: oklch(52% .035 250); cursor: pointer; font-size: 13px; opacity: .72; transition: 160ms ease-out; }
        .btn-link:hover { border-color: oklch(87% .014 250); background: oklch(97% .008 250); color: oklch(46% .12 35); opacity: 1; }
        .btn-link:focus-visible { outline: 2px solid oklch(65% .14 35); outline-offset: 2px; }
        .inp-clean { border: none; background: transparent; outline: none; }
        @media (max-width: 1180px) {
          .level-layout { grid-template-columns: 220px minmax(0, 1fr); }
          .level-panel-grid { grid-template-columns: 1fr; }
          .scoped-level-panel { max-height: 520px; }
        }
        @media (max-width: 840px) {
          .position-catalog-overview { grid-template-columns: repeat(2, minmax(0, 1fr)); }
          .position-catalog-toolbar { grid-template-columns: 1fr 1fr; }
          .position-catalog-search { grid-column: 1 / -1; }
          .position-catalog-table { overflow-x: auto; }
          .position-catalog-head, .position-catalog-row { min-width: 720px; }
          .level-layout { grid-template-columns: 1fr; }
          .level-sidebar { position: static; }
          .level-nav-list { grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); }
          .level-workspace-head { align-items: flex-start; flex-direction: column; }
        }
        @media (max-width: 640px) {
          .structure-pane { padding: 16px; }
          .structure-tabs { width: 100%; }
          .structure-section-head { align-items: flex-start; flex-direction: column; }
          .support-column { padding-inline: 10px; }
          .support-work-card { margin-left: 6px; }
          .support-work-head { padding-left: 8px; }
          .support-unit-list { margin-left: 14px; }
          .support-unit-row { align-items: flex-start; padding-left: 8px; }
          .support-position-inline { padding-left: 58px; }
          .structure-row-actions { flex-wrap: wrap; justify-content: flex-end; }
          .level-page-head { display: block; }
          .level-page-head .btn { margin-top: 12px; width: 100%; }
          .level-matrix { max-height: 420px; border: 0; background: transparent; }
          .level-matrix-head { display: none; }
          .level-matrix-row { grid-template-columns: 1fr; gap: 9px; margin-bottom: 10px; border: 1px solid #dbe5f1; border-radius: 8px; background: #fff; }
          .level-action-cell { justify-content: flex-start; }
          .scoped-compact-card summary { grid-template-columns: 1fr; }
          .scoped-summary-actions { justify-content: flex-start; flex-wrap: wrap; padding-left: 26px; }
          .scoped-mini-row { grid-template-columns: 1fr; justify-items: start; }
          .scoped-level-head { align-items: flex-start; flex-direction: column; }
        }
        /* Organization list only: leave the app shell and other tabs unchanged. */
        .workline-shell { --org-line: var(--color-border); --org-muted: var(--color-text-secondary); }
        .workline-shell .structure-section-head { background: #f3f5f8; padding: 16px 20px; }
        .workline-shell .structure-section-title strong { font-size: 18px; font-weight: 600; }
        .workline-shell .structure-section-title small,
        .workline-shell .structure-label small,
        .workline-shell .management-workline-positions p { font-size: 13px; color: var(--org-muted); }
        .workline-shell .academic-department-list { margin: 16px 16px 16px 20px; padding: 0 0 0 16px; border-left: 2px solid var(--org-line); gap: 12px; }
        .workline-shell .academic-department-card { overflow: visible; background: #fff; border: 1px solid var(--org-line); border-radius: 10px; transition: box-shadow .2s ease, border-color .2s ease, transform .2s ease; }
        .workline-shell .academic-department-card:hover { border-color: var(--color-primary-border); box-shadow: 0 4px 14px rgba(0,0,0,.06); transform: translateY(-1px); }
        .workline-shell .academic-department-row { gap: 12px; padding: 14px 16px; }
        .workline-shell .structure-label strong { white-space: normal; overflow-wrap: anywhere; font-size: 15px; }
        .workline-shell .structure-row-actions { flex-wrap: wrap; flex-shrink: 0; }
        .workline-shell .btn-sm, .workline-shell .compact-add { font-size: 14px; padding: 7px 14px; border: 1px solid var(--org-line); border-radius: 8px; background: #fff; color: var(--color-text-secondary); cursor: pointer; transition: background .15s ease, border-color .15s ease, color .15s ease; }
        .workline-shell .btn-sm:hover, .workline-shell .compact-add:hover { background: var(--color-primary-soft); border-color: var(--color-primary); color: var(--color-primary); }
        .workline-shell button:focus-visible, .workline-shell summary:focus-visible, .workline-shell [tabindex]:focus-visible { outline: 2px solid var(--color-primary); outline-offset: 2px; }
        .workline-shell .org-edit { display: inline-flex; align-items: center; justify-content: center; gap: 6px; }
        .workline-shell .academic-position-list { padding: 12px 16px 16px; border-top: 1px solid var(--org-line); border-radius: 0 0 10px 10px; background: #fff; }
        .workline-shell .pos-chip { display: inline-flex; align-items: center; justify-content: flex-start; max-width: 100%; gap: 0; min-height: 38px; position: relative; font-size: 14px; font-weight: 500; padding: 8px 14px; border-radius: 8px; border: 1px solid var(--org-line); background: #fff; color: var(--color-text); transition: border-color .15s ease, background .15s ease; }
        .workline-shell .pos-chip > span:first-child { overflow-wrap: anywhere; min-width: 0; }
        .workline-shell .pos-chip:hover { border-color: var(--color-primary); background: var(--color-primary-soft); }
        .workline-shell .chip-actions { display: inline-flex; width: 0; overflow: hidden; visibility: hidden; gap: 4px; flex-shrink: 0; }
        .workline-shell .pos-chip:hover .chip-actions, .workline-shell .pos-chip:focus-within .chip-actions { width: auto; margin-left: 8px; overflow: visible; visibility: visible; }
        .workline-shell .chip-actions button { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; padding: 0; border: 0; border-radius: 5px; background: transparent; color: var(--color-text-secondary); cursor: pointer; }
        .workline-shell .chip-actions button:hover { color: var(--color-primary); background: var(--color-primary-soft); }
        .workline-shell .chip-actions button:last-child:hover { color: var(--color-error); background: var(--color-error-bg); }
        .workline-shell .pos-chip.is-locked, .workline-shell .pos-chip.is-locked:hover { border-color: var(--org-line); background: #f3f4f6; color: var(--org-muted); cursor: default; }
        .workline-shell .badge-system { display: inline-flex; align-items: center; gap: 4px; font-size: 13px; color: var(--org-muted); background: #f3f4f6; padding: 3px 10px; border-radius: 999px; white-space: nowrap; }
        .workline-shell .academic-position-empty { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; padding: 4px 0; color: var(--org-muted); font-size: 13px; }
        .workline-shell .btn-add-dept { width: 100%; padding: 12px; border: 1.5px dashed var(--org-line); border-radius: 10px; background: transparent; color: var(--org-muted); font-size: 14px; cursor: pointer; transition: background .15s ease, border-color .15s ease, color .15s ease; }
        .workline-shell .btn-add-dept:hover { border-color: var(--color-primary); color: var(--color-primary); background: var(--color-primary-soft); }
        .workline-shell .org-action-menu { position: relative; }
        .workline-shell .org-action-menu summary { display: grid; place-items: center; min-width: 36px; min-height: 36px; border: 1px solid var(--org-line); border-radius: 8px; background: #fff; cursor: pointer; list-style: none; font-size: 20px; line-height: 1; }
        .workline-shell .org-action-menu summary::-webkit-details-marker { display: none; }
        .workline-shell .org-action-menu[open] summary { color: var(--color-primary); border-color: var(--color-primary); }
        .workline-shell .org-action-popover { position: absolute; z-index: 5; top: calc(100% + 4px); right: 0; min-width: 120px; padding: 4px; background: #fff; border: 1px solid var(--org-line); border-radius: 8px; box-shadow: 0 4px 14px rgba(0,0,0,.1); }
        .workline-shell .org-action-popover button { display: flex; align-items: center; gap: 8px; width: 100%; padding: 8px 12px; border: 0; border-radius: 5px; background: #fff; color: var(--color-error); cursor: pointer; font-size: 14px; }
        .workline-shell .org-action-popover button:hover { background: var(--color-error-bg); }
        @media (hover: none) { .workline-shell .pos-chip .chip-actions { width: auto; margin-left: 8px; overflow: visible; visibility: visible; } }
        @media (max-width: 900px) {
          .workline-shell .academic-department-row { align-items: flex-start; flex-direction: column; }
          .workline-shell .structure-row-actions { justify-content: flex-start; }
          .workline-shell .structure-section-head { flex-wrap: wrap; gap: 12px; }
        }
        @media (max-width: 768px) {
          .workline-shell .academic-department-list { margin-left: 8px; padding-left: 10px; }
          .workline-shell .management-workline-positions > .flex { align-items: flex-start; }
          .workline-shell .structure-section-head { padding: 14px; }
          .workline-shell .pos-chip { flex-wrap: wrap; }
        }
        @media (prefers-reduced-motion: reduce) { .workline-shell *, .workline-shell *::before, .workline-shell *::after { transition: none !important; animation: none !important; } }
        /* Organization list hierarchy; the surrounding dashboard shell is unchanged. */
        .workline-shell { --org-muted: #5f6673; font-size: 16px; }
        .workline-shell .workline-section { overflow: visible; }
        .workline-shell .structure-section-head { position: sticky; top: 0; z-index: 5; display: flex; flex-direction: row; align-items: center; flex-wrap: wrap; gap: 12px; padding: 16px 20px; border-left: 5px solid var(--color-primary); border-bottom: 1px solid var(--org-line); border-radius: 10px 10px 0 0; background: #faf7f5; }
        .workline-shell .structure-section-title strong { font-size: 20px; font-weight: 700; }
        .workline-shell .workline-mark { display: none; }
        .workline-shell .structure-section-title > div { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; }
        .workline-shell .structure-section-title small, .workline-shell .structure-label small { display: inline-flex; align-self: flex-start; padding: 2px 12px; border: 1px solid var(--org-line); border-radius: 999px; background: #fff; color: #5f6673; font-size: 14px; font-weight: 400; }
        .workline-shell .structure-section-head > .flex { margin-left: auto; flex-wrap: wrap; }
        .workline-shell .academic-department-list { margin: 0 16px 16px 24px; padding: 14px 0 0 16px; border-left: 2px solid #d9d2c9; gap: 14px; }
        .workline-shell .academic-department-card { border-radius: 12px; transition: box-shadow .2s ease, border-color .2s ease; }
        .workline-shell .academic-department-card:hover { transform: none; border-color: var(--color-primary-border); box-shadow: 0 3px 12px rgb(0 0 0 / .06); }
        .workline-shell .academic-department-row { flex-direction: row; align-items: center; flex-wrap: wrap; gap: 12px; padding: 14px 18px; }
        .workline-shell .academic-department-row .structure-name, .workline-shell .support-column-head .structure-name { flex: 1; }
        .workline-shell .structure-label strong { font-size: 17px; font-weight: 600; }
        .workline-shell .structure-label { gap: 6px; }
        .workline-shell .academic-department-row .structure-row-actions { margin-left: auto; }
        .workline-shell .compact-add { color: var(--color-primary); border-color: var(--color-primary-border); font-size: 14px; }
        .workline-shell .management-workline-positions { margin: 14px 16px; padding: 12px 16px; border: 0; border-radius: 10px; background: #f7f3ee; }
        .workline-shell .management-workline-positions p, .workline-shell .muted, .workline-shell .structure-empty { font-size: 14px; color: #5f6673; }
        .workline-shell .academic-position-list, .workline-shell .support-position-inline, .workline-shell .management-workline-positions > .flex:last-of-type { display: grid; gap: 0; padding: 0; border-top: 1px solid var(--org-line); background: #fff; border-radius: 0 0 10px 10px; }
        .workline-shell .pos-chip { display: flex; justify-content: flex-start; flex-wrap: nowrap; gap: 12px; width: 100%; max-width: 100%; box-sizing: border-box; min-height: 48px; padding: 8px 18px; border: 0; border-top: 1px solid #f0ece7; border-radius: 0; font-size: 16px; font-weight: 400; background: transparent; }
        .workline-shell .pos-chip:first-child { border-top: 0; }
        .workline-shell .pos-chip::before { content: ''; flex: 0 0 6px; height: 6px; border-radius: 50%; background: var(--color-primary); }
        .workline-shell .pos-chip:hover { background: #faf7f5; }
        .workline-shell .pos-chip > span:first-child { flex: 1; min-width: 0; white-space: normal; overflow-wrap: anywhere; }
        .workline-shell .pos-chip .chip-actions { display: inline-flex; flex: 0 0 auto; width: auto; visibility: visible; overflow: visible; margin: 0 0 0 auto; gap: 4px; }
        .workline-shell .pos-chip:hover .chip-actions, .workline-shell .pos-chip:focus-within .chip-actions { margin-left: auto; }
        .workline-shell .chip-actions button { flex: 0 0 36px; width: 36px; height: 36px; border: 0; border-radius: 8px; background: transparent; color: #7a7168; }
        .workline-shell .chip-actions button:hover { color: var(--color-primary); background: var(--color-primary-soft); }
        .workline-shell .chip-actions button:last-child:hover { color: #b42318; background: #fdecea; }
        .workline-shell .org-action-popover { z-index: 8; min-width: 150px; }
        .workline-shell .org-action-popover button { font-size: 14px; min-height: 40px; }
        .workline-shell .org-action-popover .org-menu-edit { color: #45413d; }
        .workline-shell .org-action-popover .org-menu-edit:hover { color: var(--color-primary); background: var(--color-primary-soft); }
        .workline-shell .support-work-head .org-action-popover, .workline-shell .support-unit-row .org-action-popover { top: auto; bottom: calc(100% + 4px); }
        .workline-shell .academic-position-empty { display: flex; align-items: center; gap: 12px; padding: 14px 18px; font-size: 14px; }
        .workline-shell .academic-position-empty .compact-add { border: 0; padding: 4px; background: transparent; text-decoration: underline; }
        .workline-shell .btn-add-dept { padding: 12px; border: 1.5px dashed #d9d2c9; border-radius: 12px; font-size: 14px; }
        .workline-shell .org-collapse-toggle { display: inline-grid; place-items: center; flex: 0 0 36px; width: 36px; height: 36px; padding: 0; border: 0; border-radius: 7px; background: transparent; color: #7a7168; cursor: pointer; }
        .workline-shell .org-collapse-toggle svg { width: 14px; height: 14px; flex: none; }
        .workline-shell .org-collapse-toggle:hover { background: var(--color-primary-soft); color: var(--color-primary); }
        .workline-shell .org-collapse-toggle[aria-expanded="false"] svg { transform: rotate(-90deg); }
        .workline-shell .org-collapse { display: grid; grid-template-rows: 1fr; transition: grid-template-rows .25s cubic-bezier(.4,0,.2,1); }
        .workline-shell .org-collapse.is-closed { grid-template-rows: 0fr; }
        .workline-shell .org-collapse-inner { min-height: 0; overflow: hidden; }
        .workline-shell .support-columns { margin-left: 24px; padding-left: 16px; border-left: 2px solid #d9d2c9; }
        .workline-shell .support-column-head { flex-wrap: wrap; }
        .workline-shell .support-work-head, .workline-shell .support-unit-row { flex-wrap: wrap; }
        .workline-shell .structure-type-tag { font-size: 14px; }
        @media (max-width: 768px) { .workline-shell .academic-department-list, .workline-shell .support-columns { margin-left: 8px; padding-left: 10px; }.workline-shell .structure-section-head { padding: 12px 14px; }.workline-shell .structure-section-head > .flex { margin-left: 0; }.workline-shell .academic-department-row { padding: 12px; }.workline-shell .pos-chip { gap: 8px; padding: 8px 12px; } }
        @media (prefers-reduced-motion: reduce) { .workline-shell .org-collapse { transition: none !important; } }
      `}</style>
    </>;} });



export default AdminOrgStructure;
</script>
